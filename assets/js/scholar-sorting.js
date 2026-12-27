/**
 * Google Scholar Profile
 * Handles interactive sorting and pagination for publications table
 *
 * Several [scholar_profile] shortcodes can share one page, so all sorting
 * state is kept per table - never in page-wide variables.
 */

(function() {
  'use strict';

  const SORT_FIELDS = ['title', 'year', 'citations'];

  /** @type {WeakMap<HTMLTableElement, {publications: Array, sortBy: ?string, order: string, pagination: ?Object}>} */
  const tableState = new WeakMap();

  /**
   * Initialize sorting and pagination functionality when DOM is ready
   */
  function initSorting() {
      const tables = document.querySelectorAll('.scholar-publications-table[data-sortable="true"]');

      tables.forEach(table => {
          tableState.set(table, {
              publications: readPublications(table),
              sortBy: null,
              order: 'desc',
              pagination: readPaginationData(table)
          });

          const headers = table.querySelectorAll('th.sortable');
          headers.forEach(header => {
              header.addEventListener('click', handleSort);
              header.addEventListener('keydown', handleKeyDown);
          });
      });

      initPaginationHandlers();
  }

  /**
   * Pagination data the shortcode stores on the table's profile container.
   */
  function readPaginationData(table) {
      const profile = table.closest('.scholar-profile');
      const attr = profile && profile.getAttribute('data-pagination');
      if (!attr) {
          return null;
      }
      try {
          return JSON.parse(attr);
      } catch (e) {
          console.error('Failed to parse pagination data:', e);
          return null;
      }
  }

  /**
   * Snapshot this table's rows (current page only) for client-side sorting.
   */
  function readPublications(table) {
      const publications = [];

      table.querySelectorAll('.publications-tbody tr').forEach(row => {
          const titleEl = row.querySelector('.scholar-publication-title');
          const yearEl = row.querySelector('.publication-year');
          const citationsEl = row.querySelector('.publication-citations');

          if (titleEl && yearEl && citationsEl) {
              publications.push({
                  title: titleEl.textContent.trim(),
                  year: parseInt(yearEl.getAttribute('data-year'), 10) || 0,
                  citations: parseInt(citationsEl.getAttribute('data-citations'), 10) || 0,
                  element: row.cloneNode(true)
              });
          }
      });

      return publications;
  }

  /**
   * Initialize pagination click handlers
   */
  function initPaginationHandlers() {
      document.querySelectorAll('.scholar-pagination a').forEach(link => {
          link.addEventListener('click', handlePaginationClick);
      });
  }

  /**
   * Show a loading state while the browser follows a pagination link.
   */
  function handlePaginationClick(event) {
      const pagination = event.currentTarget.closest('.scholar-pagination');
      if (pagination) {
          pagination.classList.add('loading');
      }
  }

  /**
   * Handle keyboard navigation for accessibility
   */
  function handleKeyDown(event) {
      if (event.key === 'Enter' || event.key === ' ') {
          event.preventDefault();
          handleSort.call(this, event);
      }
  }

  /**
   * Handle sort button clicks
   */
  function handleSort(event) {
      const header = event.currentTarget;
      const table = header.closest('table');
      const state = tableState.get(table);
      const sortBy = header.getAttribute('data-sort');

      if (!state || !SORT_FIELDS.includes(sortBy)) {
          return;
      }

      // Same column toggles the order; a new column starts descending.
      if (state.sortBy === sortBy) {
          state.order = state.order === 'desc' ? 'asc' : 'desc';
      } else {
          state.sortBy = sortBy;
          state.order = 'desc';
      }

      updateSortIndicators(table, header, state.order);
      sortTable(table, state);
      updateAriaLabel(header, sortBy, state.order);

      // Remember the sort in the URL (the shortcode applies it to all pages
      // on the next load) and reset only this table's own page param.
      const pageArg = (state.pagination && state.pagination.page_arg) || 'scholar_page';
      updateURLWithSort(sortBy, state.order, pageArg);
      showSortMessage(table, state);
  }

  /**
   * Update URL with sort parameters and reset this table to page 1
   */
  function updateURLWithSort(sortBy, sortOrder, pageArg) {
      const url = new URL(window.location.href);
      url.searchParams.set('scholar_sort_by', sortBy);
      url.searchParams.set('scholar_sort_order', sortOrder);
      // Other embedded profiles keep their own scholar_page_* param.
      url.searchParams.delete(pageArg);

      window.history.replaceState({}, '', url.pathname + url.search + url.hash);
  }

  /**
   * Tell the visitor that only the current page was re-ordered and that a
   * reload sorts every page (the URL now carries the sort parameters).
   */
  function showSortMessage(table, state) {
      if (!state.pagination || state.pagination.total_pages <= 1) {
          return;
      }

      const container = table.parentNode;
      const existing = container.querySelector('.scholar-sort-message');
      if (existing) {
          existing.remove();
      }

      const message = document.createElement('div');
      message.className = 'scholar-sort-message';
      // Built with DOM nodes, not innerHTML: the URL comes from the address
      // bar and must never be parsed as markup.
      const refreshLink = document.createElement('a');
      refreshLink.href = window.location.href;
      refreshLink.textContent = 'Refresh page';
      message.append('📄 Sorting applied to current page. ', refreshLink, ' to sort all publications.');
      message.style.cssText = `
          background: #e7f3ff;
          border: 1px solid #2271b1;
          border-radius: 4px;
          padding: 8px 12px;
          margin: 10px 0;
          font-size: 14px;
          color: #2271b1;
      `;

      container.insertBefore(message, table);

      setTimeout(() => {
          message.remove();
      }, 5000);
  }

  /**
   * Update visual sort indicators
   */
  function updateSortIndicators(table, activeHeader, order) {
      table.querySelectorAll('th.sortable').forEach(header => {
          header.classList.remove('sorted-asc', 'sorted-desc');
          const arrow = header.querySelector('.sort-arrow');
          if (arrow) {
              arrow.textContent = '';
          }
      });

      activeHeader.classList.add(order === 'asc' ? 'sorted-asc' : 'sorted-desc');
      const arrow = activeHeader.querySelector('.sort-arrow');
      if (arrow) {
          arrow.textContent = order === 'asc' ? ' ↑' : ' ↓';
      }
  }

  /**
   * Update ARIA label for accessibility: describes what the next activation does.
   */
  function updateAriaLabel(header, sortBy, currentOrder) {
      const nextOrder = currentOrder === 'desc' ? 'ascending' : 'descending';
      header.setAttribute('aria-label', `Sort by ${sortBy} (${nextOrder})`);
  }

  /**
   * Compare two publications. Matches Google Scholar (and the shortcode's
   * server-side sort) with secondary sorting:
   * - Sort by year → secondary sort by citations (descending)
   * - Sort by citations → secondary sort by year (descending)
   */
  function comparePublications(a, b, sortBy, order) {
      let valueA = a[sortBy];
      let valueB = b[sortBy];

      if (sortBy === 'title') {
          valueA = valueA.toLowerCase();
          valueB = valueB.toLowerCase();
      }

      if (valueA !== valueB) {
          if (order === 'asc') {
              return valueA < valueB ? -1 : 1;
          }
          return valueA > valueB ? -1 : 1;
      }

      if (sortBy === 'year') {
          return b.citations - a.citations;
      }
      if (sortBy === 'citations') {
          return b.year - a.year;
      }
      return 0;
  }

  /**
   * Re-order this table's rows (current page only).
   */
  function sortTable(table, state) {
      const tbody = table.querySelector('.publications-tbody');
      if (!tbody || state.publications.length === 0) {
          return;
      }

      const sorted = [...state.publications].sort((a, b) => comparePublications(a, b, state.sortBy, state.order));

      tbody.replaceChildren(...sorted.map(pub => pub.element.cloneNode(true)));

      table.classList.add('sorting-updated');
      setTimeout(() => {
          table.classList.remove('sorting-updated');
      }, 300);
  }

  /**
   * Show the sort indicators for a sort that came in via the URL (the
   * shortcode already rendered the rows in that order).
   */
  function initURLBasedSorting() {
      const params = new URLSearchParams(window.location.search);
      const sortBy = params.get('scholar_sort_by');
      const sortOrder = params.get('scholar_sort_order') === 'asc' ? 'asc' : 'desc';

      if (!SORT_FIELDS.includes(sortBy)) {
          return;
      }

      document.querySelectorAll('.scholar-publications-table[data-sortable="true"]').forEach(table => {
          const header = table.querySelector(`th[data-sort="${sortBy}"]`);
          const state = tableState.get(table);
          if (header && state) {
              state.sortBy = sortBy;
              state.order = sortOrder;
              updateSortIndicators(table, header, sortOrder);
              updateAriaLabel(header, sortBy, sortOrder);
          }
      });
  }

  /**
   * Add pagination loading states
   */
  function initPaginationLoadingStates() {
      if (!document.querySelector('.scholar-pagination-wrapper')) {
          return;
      }

      const style = document.createElement('style');
      style.textContent = `
          .scholar-pagination.loading {
              opacity: 0.6;
              pointer-events: none;
          }
          .scholar-pagination.loading::after {
              content: "";
              position: absolute;
              top: 50%;
              left: 50%;
              width: 20px;
              height: 20px;
              margin: -10px 0 0 -10px;
              border: 2px solid #ccc;
              border-top-color: #2271b1;
              border-radius: 50%;
              animation: spin 1s linear infinite;
          }
          @keyframes spin {
              to { transform: rotate(360deg); }
          }
      `;
      document.head.appendChild(style);
  }

  /**
   * Initialize when DOM is ready
   */
  function init() {
      initSorting();
      initURLBasedSorting();
      initPaginationLoadingStates();
  }

  if (document.readyState === 'loading') {
      document.addEventListener('DOMContentLoaded', init);
  } else {
      init();
  }

})();
