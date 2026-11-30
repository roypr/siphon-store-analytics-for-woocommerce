/**
 * Siphon Store Analytics for WooCommerce — Side panel renderers (SQL, History, Library, Suggested)
 *
 * @package SILC_WooInsight_AI
 */

/* global wp */

import { LIBRARY_ITEMS, SUGGESTED_PROMPTS, getTypeLabel } from './utils.js';

var el = wp.element.createElement;
var Button = wp.components.Button;
var __ = wp.i18n.__;
var sprintf = wp.i18n.sprintf;

/**
 * Get the title for a panel key.
 *
 * @param {string} panel Panel key.
 * @return {string} Title.
 * */

export function getPanelTitle(panel) {
	var titles = {
		sql: __('SQL & Details', 'siphon-store-analytics-for-woocommerce'),
		history: __('History', 'siphon-store-analytics-for-woocommerce'),
		library: __('Library', 'siphon-store-analytics-for-woocommerce'),
		suggested: __('Suggested Prompts', 'siphon-store-analytics-for-woocommerce'),
		settings: __('Settings', 'siphon-store-analytics-for-woocommerce'),
	};
	return titles[panel] || panel;
}

/**
 * Render the SQL details panel.
 *
 * @param {Object}  props
 * @param {boolean} props.hasRun
 * @param {boolean} props.isLoading
 * @param {Object|null} props.insightData
 * @return {Object|null} Element.
 */
export function renderSqlPanel(props) {
	if (!props.hasRun) {
		return el('p', { className: 'silc-wia-muted' }, __('Ask a question first \u2014 the generated SQL and execution details will appear here.', 'siphon-store-analytics-for-woocommerce'));
	}

	if (props.isLoading) {
		return el('p', { className: 'silc-wia-muted' }, __('Generating\u2026', 'siphon-store-analytics-for-woocommerce'));
	}

	if (!props.insightData) {
		return el('p', { className: 'silc-wia-muted' }, __('No SQL to show yet.', 'siphon-store-analytics-for-woocommerce'));
	}

	var parts = [];
	var insightData = props.insightData;
	var query = insightData.query;

	// The interpolated statement is for reading only: the executable unit is
	// the template + params pair below, and replay never parses this string.
	if (insightData.sql_display) {
		parts.push(
			el('div', { key: 'sql-label', style: { fontSize: '12px', fontWeight: 600, color: '#787c82', marginBottom: '6px' } }, __('SQL Query (display only)', 'siphon-store-analytics-for-woocommerce')),
			el('div', { key: 'sql', className: 'silc-wia-sql-display' }, insightData.sql_display)
		);
	}

	// The replayable representation: template + ordered parameters.
	if (query && query.template) {
		parts.push(
			el('div', { key: 'template-label', style: { fontSize: '12px', fontWeight: 600, color: '#787c82', margin: '12px 0 6px' } }, __('Query template', 'siphon-store-analytics-for-woocommerce')),
			el('div', { key: 'template', className: 'silc-wia-sql-display' }, query.template)
		);

		if (Array.isArray(query.params) && query.params.length > 0) {
			parts.push(
				el('div', { key: 'params-label', style: { fontSize: '12px', fontWeight: 600, color: '#787c82', margin: '12px 0 6px' } }, __('Parameters', 'siphon-store-analytics-for-woocommerce')),
				el('div', { key: 'params', className: 'silc-wia-sql-display' },
					query.params.map(function (value, index) {
						return el('div', { key: index },
							el('strong', null, (index + 1) + ':'), ' ',
							typeof value === 'string' ? JSON.stringify(value) : String(value)
						);
					})
				)
			);
		}
	}

	// Execution meta.
	var metaItems = [];
	if (insightData.sql_time_ms) {
		/* translators: %s: query execution time in milliseconds. */
		metaItems.push({ label: __('Execution time', 'siphon-store-analytics-for-woocommerce'), value: sprintf(__('%s ms', 'siphon-store-analytics-for-woocommerce'), insightData.sql_time_ms) });
	}
	if (typeof insightData.rows_returned !== 'undefined') {
		metaItems.push({ label: __('Rows returned', 'siphon-store-analytics-for-woocommerce'), value: insightData.rows_returned });
	}
	if (insightData.type) {
		metaItems.push({ label: __('Output type', 'siphon-store-analytics-for-woocommerce'), value: getTypeLabel(insightData.type) });
	}

	if (metaItems.length > 0) {
		parts.push(
			el('div', { key: 'meta', className: 'silc-wia-sql-meta' },
				metaItems.map(function (m, i) {
					return el('span', { key: i, className: 'silc-wia-sql-meta-item' },
						el('strong', null, m.label + ':'), ' ', m.value
					);
				})
			)
		);
	}

	return el('div', null, parts);
}

/**
 * Render the History panel.
 *
 * @param {Object}   props
 * @param {Array}    props.insightHistory
 * @param {Function} props.handleLoadHistory
 * @param {Function} props.handleClearHistory
 * @return {Object} Element.
 */
export function renderHistoryPanel(props) {
	var items = [];

	if (!props.insightHistory || props.insightHistory.length === 0) {
		items.push(el('p', { key: 'empty', className: 'silc-wia-muted' }, __('No insight history yet.', 'siphon-store-analytics-for-woocommerce')));
	} else {
		items.push(
			el('div', { key: 'clear', style: { textAlign: 'right', marginBottom: '8px' } },
				el(Button, {
					isSmall: true,
					isDestructive: true,
					variant: 'link',
					onClick: props.handleClearHistory,
				}, __('Clear', 'siphon-store-analytics-for-woocommerce'))
			)
		);

		props.insightHistory.forEach(function (item, idx) {
			var typeIcon = '';
			if (item.type === 'chart') typeIcon = '\uD83D\uDCCA';
			else if (item.type === 'list') typeIcon = '\uD83D\uDCCB';
			else if (item.type === 'answer') typeIcon = '\u2139\uFE0F';

			var displayTitle = item.title || item.question || __('(Unknown)', 'siphon-store-analytics-for-woocommerce');

			// Entries created before the query object existed cannot be replayed;
			// they stay visible with the question and title so the user can ask
			// again.
			var canReplay = !!item.query;

			// The raw type is an API value; the meta line shows its label.
			var metaText = getTypeLabel(item.type);
			if (item.sql_time_ms) {
				/* translators: %s: query execution time in milliseconds. */
				metaText += ' \u00B7 ' + sprintf(__('%s ms', 'siphon-store-analytics-for-woocommerce'), item.sql_time_ms);
			}
			if (item.time) {
				metaText += ' \u00B7 ' + item.time;
			}
			if (!canReplay) {
				metaText += ' \u00B7 ' + __('Older entry — ask the question again to regenerate', 'siphon-store-analytics-for-woocommerce');
			}

			items.push(
				el('div', {
					key: item.id || idx,
					className: 'silc-wia-history-item-panel' + (canReplay ? '' : ' silc-wia-history-item-legacy'),
					onClick: function () { props.handleLoadHistory(item); },
				},
					el('div', { className: 'title-row' },
						el('span', { className: 'type-icon' }, typeIcon),
						el('span', { className: 'title' }, displayTitle)
					),
					el('div', { className: 'meta' }, metaText)
				)
			);
		});
	}

	return el('div', null, items);
}

/**
 * Render the Library panel.
 *
 * Displays pre-built insight items that can be executed without AI.
 * Supports regex search across item questions.
 * On click: passes the full library item to handleLibraryItem which
 * executes the SQL directly (same pipeline as the Refresh button).
 *
 * @param {Object}   props
 * @param {Function} props.handleLibraryItem  Called with the full library item.
 * @param {string}   props.librarySearchQuery Current search string.
 * @param {Function} props.setLibrarySearchQuery  Setter for search string.
 * @return {Object} Element.
 */
export function renderLibraryPanel(props) {
	var searchQuery = props.librarySearchQuery || '';
	var setSearchQuery = props.setLibrarySearchQuery;

	var isSearching = searchQuery.trim().length > 0;

	// Attempt to build a case-insensitive regex from the query.
	var regex = null;
	var regexValid = true;
	if (isSearching) {
		try {
			regex = new RegExp(searchQuery, 'i');
		} catch (e) { // eslint-disable-line no-unused-vars
			regexValid = false;
		}
	}

	// Filter items by search query.
	var filteredItems = LIBRARY_ITEMS;
	if (isSearching && regexValid) {
		filteredItems = LIBRARY_ITEMS.filter(function (item) {
			return regex.test(item.question) || regex.test(item.title);
		});
	}

	// Build item elements.
	var itemElements = filteredItems.map(function (item) {
		var typeIcon = '';
		if (item.type === 'chart') typeIcon = '\uD83D\uDCCA ';
		else if (item.type === 'list') typeIcon = '\uD83D\uDCCB ';
		else if (item.type === 'answer') typeIcon = '\u2139\uFE0F ';

		return el('div', {
			key: item.id,
			className: 'silc-wia-library-item',
			onClick: function () {
				props.handleLibraryItem(item);
			},
		},
			el('span', { className: 'icon' }, typeIcon),
			el('span', { className: 'text' }, item.question),
			item.title
				? el('span', { className: 'desc' }, item.title)
				: null
		);
	});

	// Search input + content.
	return el('div', null,

		// Search bar.
		el('div', { className: 'silc-wia-library-search', style: { marginBottom: '12px' } },
			el('input', {
				type: 'text',
				placeholder: __('Search library\u2026', 'siphon-store-analytics-for-woocommerce'),
				value: searchQuery,
				onChange: function (e) { setSearchQuery(e.target.value); },
				style: { width: '100%', boxSizing: 'border-box' },
			})
		),

		// Invalid regex warning.
		!regexValid
			? el('p', { className: 'silc-wia-muted', style: { color: '#b32d2e', fontSize: '12px', margin: '0 0 8px' } },
				__('Invalid regex pattern.', 'siphon-store-analytics-for-woocommerce')
			)
			: null,

		// No-match message or items.
		isSearching && regexValid && filteredItems.length === 0
			? el('p', { className: 'silc-wia-muted' }, (
				/* translators: %s: the search term typed by the user. */
				sprintf(__('No library items match "%s".', 'siphon-store-analytics-for-woocommerce'), searchQuery)
			))
			: el('div', { className: 'silc-wia-library-list' }, itemElements)
	);
}


/**
 * Render the Suggested Prompts panel.
 *
 * @param {Object}   props
 * @param {Function} props.setQuestion
 * @param {Function} props.setActivePanel
 * @param {Function} props.handleAsk
 * @return {Object} Element.
 */
export function renderSuggestedPanel(props) {
	var chips = SUGGESTED_PROMPTS.map(function (p, i) {
		return el('div', {
			key: i,
			className: 'silc-wia-suggested-panel-chip',
			onClick: function () {
				props.setActivePanel(null);
				props.handleAsk(p.text);
			},
		},
			el('span', { className: 'icon' }, p.icon),
			el('span', { className: 'text' }, p.text)
		);
	});

	return el('div', { className: 'silc-wia-suggested-panel' }, chips);
}
