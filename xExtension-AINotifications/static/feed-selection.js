(function () {
	'use strict';

	function initFeedSelection() {
		const root = document.getElementById('ai-feed-selection');
		const form = document.getElementById('ai-notifications-settings');
		const jsonInput = document.getElementById('feed_selection_json');
		if (!root || !form || !jsonInput) return;

		let rules;
		try {
			rules = JSON.parse(jsonInput.value || '{"categories":{},"feeds":{}}');
		} catch (error) {
			rules = { categories: {}, feeds: {} };
		}
		rules.categories = rules.categories || {};
		rules.feeds = rules.feeds || {};

		const categoryBoxes = Array.from(root.querySelectorAll('.ai-category-checkbox'));
		const feedBoxes = Array.from(root.querySelectorAll('.ai-feed-checkbox'));

		function selectedFor(feedBox) {
			const feedId = String(feedBox.dataset.feedId);
			const categoryId = String(feedBox.dataset.categoryId);
			if (Object.prototype.hasOwnProperty.call(rules.feeds, feedId)) {
				return Boolean(rules.feeds[feedId]);
			}
			return Boolean(rules.categories[categoryId]);
		}

		function syncJson() {
			jsonInput.value = JSON.stringify(rules);
		}

		function updateCategory(categoryId) {
			const children = feedBoxes.filter((box) => String(box.dataset.categoryId) === String(categoryId));
			const selectedCount = children.filter(selectedFor).length;
			const categoryBox = categoryBoxes.find((box) => String(box.dataset.categoryId) === String(categoryId));
			if (categoryBox) {
				categoryBox.checked = children.length > 0 && selectedCount === children.length;
				categoryBox.indeterminate = selectedCount > 0 && selectedCount < children.length;
				const count = categoryBox.closest('summary')?.querySelector('.help');
				if (count) count.textContent = selectedCount + '/' + children.length + ' selected';
			}
			children.forEach((box) => { box.checked = selectedFor(box); });
		}

		categoryBoxes.forEach((box) => {
			updateCategory(box.dataset.categoryId);
			box.addEventListener('click', (event) => event.stopPropagation());
			box.addEventListener('change', () => {
				const categoryId = String(box.dataset.categoryId);
				rules.categories[categoryId] = box.checked;
				feedBoxes
					.filter((feedBox) => String(feedBox.dataset.categoryId) === categoryId)
					.forEach((feedBox) => {
						delete rules.feeds[String(feedBox.dataset.feedId)];
						feedBox.checked = box.checked;
					});
				updateCategory(categoryId);
				syncJson();
			});
		});

		feedBoxes.forEach((box) => {
			box.addEventListener('change', () => {
				const feedId = String(box.dataset.feedId);
				const categoryId = String(box.dataset.categoryId);
				const categoryDefault = Boolean(rules.categories[categoryId]);
				if (box.checked === categoryDefault) {
					delete rules.feeds[feedId];
				} else {
					rules.feeds[feedId] = box.checked;
				}
				updateCategory(categoryId);
				syncJson();
			});
		});

		form.addEventListener('submit', syncJson);
		syncJson();
	}

	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', initFeedSelection, { once: true });
	} else {
		initFeedSelection();
	}
}());
