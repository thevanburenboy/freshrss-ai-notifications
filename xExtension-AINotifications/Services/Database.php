<?php

declare(strict_types=1);

/**
 * Storage for the current FreshRSS user.
 * Minz_ModelPdo applies FreshRSS's per-user PostgreSQL table prefix to `_...` names.
 */
final class AINotificationsDatabase extends Minz_ModelPdo {
	public function installSchema(): bool {
		$sql = [
			<<<'SQL'
			CREATE TABLE IF NOT EXISTS `_ai_notifications_queue` (
				id BIGSERIAL PRIMARY KEY,
				feed_id INTEGER NOT NULL,
				guid TEXT NOT NULL,
				status VARCHAR(16) NOT NULL DEFAULT 'pending',
				attempts INTEGER NOT NULL DEFAULT 0,
				next_attempt_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
				last_error TEXT NULL,
				created_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
				updated_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
				UNIQUE (feed_id, guid)
			)
			SQL,
			<<<'SQL'
			CREATE TABLE IF NOT EXISTS `_ai_notifications_results` (
				id BIGSERIAL PRIMARY KEY,
				entry_id VARCHAR(32) NULL,
				feed_id INTEGER NOT NULL,
				guid TEXT NOT NULL,
				score SMALLINT NOT NULL,
				topics TEXT NOT NULL,
				reason TEXT NOT NULL,
				interest_matches TEXT NOT NULL,
				decision VARCHAR(16) NOT NULL,
				model VARCHAR(255) NOT NULL,
				content_hash CHAR(40) NOT NULL,
				classified_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
				UNIQUE (feed_id, guid)
			)
			SQL,
		];

		foreach ($sql as $statement) {
			if ($this->pdo->exec($statement) === false) {
				$info = $this->pdo->errorInfo();
				Minz_Log::error('AI Notifications schema error: ' . json_encode($info));
				return false;
			}
		}
		return true;
	}

	public function enqueue(int $feedId, string $guid): void {
		$sql = <<<'SQL'
			INSERT INTO `_ai_notifications_queue` (feed_id, guid)
			VALUES (:feed_id, :guid)
			ON CONFLICT (feed_id, guid) DO NOTHING
			SQL;
		$statement = $this->pdo->prepare($sql);
		$statement->execute([':feed_id' => $feedId, ':guid' => $guid]);
	}

	/** @return list<array{id:int,feed_id:int,guid:string,attempts:int}> */
	public function claimBatch(int $limit): array {
		$limit = max(1, min(20, $limit));

		// Recover jobs left in "processing" if PHP or the container stopped mid-batch.
		// Two hours exceeds the worst-case duration of the configured batch at the
		// maximum per-request timeout, avoiding accidental concurrent re-claims.
		$this->pdo->exec(<<<'SQL'
			UPDATE `_ai_notifications_queue`
			SET status = 'pending', updated_at = CURRENT_TIMESTAMP,
				last_error = COALESCE(last_error, 'Recovered stale processing lease.')
			WHERE status = 'processing'
				AND updated_at < CURRENT_TIMESTAMP - INTERVAL '2 hours'
			SQL);

		$sql = <<<'SQL'
			WITH picked AS (
				SELECT id
				FROM `_ai_notifications_queue`
				WHERE status = 'pending' AND next_attempt_at <= CURRENT_TIMESTAMP
				ORDER BY id
				LIMIT :limit
				FOR UPDATE SKIP LOCKED
			)
			UPDATE `_ai_notifications_queue` AS jobs
			SET status = 'processing', updated_at = CURRENT_TIMESTAMP
			FROM picked
			WHERE jobs.id = picked.id
			RETURNING jobs.id, jobs.feed_id, jobs.guid, jobs.attempts
			SQL;
		$statement = $this->pdo->prepare($sql);
		$statement->bindValue(':limit', $limit, PDO::PARAM_INT);
		$statement->execute();
		$rows = $statement->fetchAll(PDO::FETCH_ASSOC);
		return is_array($rows) ? $rows : [];
	}

	public function complete(int $jobId): void {
		$statement = $this->pdo->prepare(<<<'SQL'
			UPDATE `_ai_notifications_queue`
			SET status = 'done', last_error = NULL, updated_at = CURRENT_TIMESTAMP
			WHERE id = :id
			SQL);
		$statement->execute([':id' => $jobId]);
	}

	public function retry(int $jobId, int $previousAttempts, string $error): void {
		$attempts = $previousAttempts + 1;
		$failed = $attempts >= 5;
		$delaySeconds = min(3600, 60 * (2 ** min($attempts - 1, 5)));
		$nextAttempt = date(DATE_ATOM, time() + $delaySeconds);
		$statement = $this->pdo->prepare(<<<'SQL'
			UPDATE `_ai_notifications_queue`
			SET status = :status,
				attempts = :attempts,
				next_attempt_at = :next_attempt_at,
				last_error = :last_error,
				updated_at = CURRENT_TIMESTAMP
			WHERE id = :id
			SQL);
		$statement->execute([
			':status' => $failed ? 'failed' : 'pending',
			':attempts' => $attempts,
			':next_attempt_at' => $nextAttempt,
			':last_error' => mb_substr($error, 0, 1000),
			':id' => $jobId,
		]);
		Minz_Log::warning('AI Notifications job ' . $jobId . ' ' . ($failed ? 'failed permanently' : 'will retry') . ': ' . $error);
	}

	/** @param array{score:int,topics:list<string>,reason:string,interest_matches:list<string>} $result */
	public function saveResult(FreshRSS_Entry $entry, array $result, string $model, int $threshold): void {
		$content = strip_tags($entry->content());
		$contentHash = sha1($entry->title() . "\n" . $content . "\n" . $entry->link());
		$decision = $result['score'] >= $threshold ? 'notify' : 'skip';
		$statement = $this->pdo->prepare(<<<'SQL'
			INSERT INTO `_ai_notifications_results`
				(entry_id, feed_id, guid, score, topics, reason, interest_matches, decision, model, content_hash, classified_at)
			VALUES
				(:entry_id, :feed_id, :guid, :score, :topics, :reason, :interest_matches, :decision, :model, :content_hash, CURRENT_TIMESTAMP)
			ON CONFLICT (feed_id, guid) DO UPDATE SET
				entry_id = EXCLUDED.entry_id,
				score = EXCLUDED.score,
				topics = EXCLUDED.topics,
				reason = EXCLUDED.reason,
				interest_matches = EXCLUDED.interest_matches,
				decision = EXCLUDED.decision,
				model = EXCLUDED.model,
				content_hash = EXCLUDED.content_hash,
				classified_at = CURRENT_TIMESTAMP
			SQL);
		$statement->execute([
			':entry_id' => $entry->id(),
			':feed_id' => $entry->feedId(),
			':guid' => $entry->guid(),
			':score' => $result['score'],
			':topics' => json_encode($result['topics'], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE),
			':reason' => $result['reason'],
			':interest_matches' => json_encode($result['interest_matches'], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE),
			':decision' => $decision,
			':model' => $model,
			':content_hash' => $contentHash,
		]);
	}
}
