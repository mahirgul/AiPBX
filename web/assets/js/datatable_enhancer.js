/**
 * Universal Unified DataTables Enhancer Module (AI PBX)
 * Provides instant live search, column sorting, and smart pagination.
 */
(function() {
    'use strict';

    function initTableEnhancer(table) {
        if (!table || !(table instanceof HTMLElement)) return;
        
        // Skip tables explicitly opted out or already enhanced
        if (table.dataset.dtEnhanced === 'true' || 
            table.dataset.noDt === 'true' || 
            table.classList.contains('no-dt')) {
            return;
        }

        let tbody = table.querySelector('tbody');
        if (!tbody) return;

        // Skip permission matrix tables
        if (table.classList.contains('perm-matrix-table')) {
            return;
        }

        let thead = table.querySelector('thead');
        let headerCells = thead ? Array.from(thead.querySelectorAll('th')) : [];

        // Collect data rows (skip empty placeholder rows and no-match rows)
        let rows = Array.from(tbody.children).filter(row => {
            if (row.tagName !== 'TR') return false;
            if (row.classList.contains('empty-row') || row.classList.contains('dt-no-match-row')) return false;
            if (row.querySelector('.empty-table-box')) return false;
            if (headerCells.length > 1 && row.children.length === 1 && row.children[0].colSpan > 1) return false;
            return true;
        });

        // Mark as enhanced to prevent duplicate processing
        table.dataset.dtEnhanced = 'true';

        // Prepare row data cache
        let allRowData = rows.map((row, index) => ({
            element: row,
            originalIndex: index,
            visible: true,
            text: row.textContent.toLowerCase().replace(/\s+/g, ' ')
        }));

        let currentSearchQuery = '';
        let currentSortCol = -1;
        let currentSortDir = 'asc';
        let pageSize = 25;
        let currentPage = 1;

        // Create Controls Bar (Search + Length)
        const searchPh = __('js.dt.search').replace(/\s*[（(][^）)]*[）)]\s*/g, '').trim();
        const controlsBar = document.createElement('div');
        controlsBar.className = 'dt-controls-bar';
        controlsBar.innerHTML = `
            <div class="dt-search-box">
                <i class="fas fa-search"></i>
                <input type="text" class="form-control dt-search-input" placeholder="${searchPh}" value="">
            </div>
            <div class="dt-length-box">
                <select class="form-control dt-length-select" aria-label="${__('js.dt.show')}">
                    <option value="10">${__('js.dt.n_rows', 10)}</option>
                    <option value="25" selected>${__('js.dt.n_rows', 25)}</option>
                    <option value="50">${__('js.dt.n_rows', 50)}</option>
                    <option value="100">${__('js.dt.n_rows', 100)}</option>
                    <option value="-1">${__('js.dt.all')}</option>
                </select>
            </div>
        `;

        // Insert Controls Bar directly above table
        if (table.id) {
            const escId = (window.CSS && CSS.escape) ? CSS.escape(table.id) : table.id;
            const beforeSlot = document.querySelector('[data-dt-before="' + escId + '"]');
            const searchBox = controlsBar.querySelector('.dt-search-box');
            if (beforeSlot && searchBox) {
                Array.from(beforeSlot.children).forEach((child) => controlsBar.insertBefore(child, searchBox));
                beforeSlot.remove();
            }
            const afterSlot = document.querySelector('[data-dt-after="' + escId + '"]');
            const lengthBox = controlsBar.querySelector('.dt-length-box');
            if (afterSlot && lengthBox) {
                Array.from(afterSlot.children).forEach((child) => controlsBar.insertBefore(child, lengthBox));
                afterSlot.remove();
            }
        }
        const tableParent = table.parentNode;
        tableParent.insertBefore(controlsBar, table);

        // Create Pagination Bar directly below table
        const paginationBar = document.createElement('div');
        paginationBar.className = 'dt-pagination-bar';
        paginationBar.innerHTML = `
            <div class="dt-info"></div>
            <div class="dt-pagination-nav"></div>
        `;
        if (table.nextSibling) {
            tableParent.insertBefore(paginationBar, table.nextSibling);
        } else {
            tableParent.appendChild(paginationBar);
        }

        const searchInput = controlsBar.querySelector('.dt-search-input');
        if (table.dataset.dtServerQ) {
            searchInput.value = table.dataset.dtServerQ;
        }
        const lengthSelect = controlsBar.querySelector('.dt-length-select');
        const infoEl = paginationBar.querySelector('.dt-info');
        const navEl = paginationBar.querySelector('.dt-pagination-nav');

        // Submit optional server filter form on Enter; otherwise prevent accidental form submission
        searchInput.addEventListener('keydown', function(e) {
            if (e.key === 'Enter') {
                e.preventDefault();
                e.stopPropagation();
                if (table.dataset.dtServerForm) {
                    const form = document.getElementById(table.dataset.dtServerForm);
                    if (form) {
                        const qInput = form.querySelector('input[name="q"]');
                        if (qInput) qInput.value = searchInput.value.trim();
                        form.submit();
                    }
                }
            }
        });

        // Setup Header Click Sorting
        headerCells.forEach((th, colIndex) => {
            const thText = th.textContent.trim().toLowerCase();
            const isActions = th.classList.contains('text-right')
                || th.classList.contains('u-text-right')
                || th.classList.contains('row-drag-handle')
                || !!th.querySelector('input[type="checkbox"]')
                || thText === ''
                || thText === 'eylemler'
                || thText === 'eylem'
                || thText === 'actions'
                || thText === 'action';
            if (isActions || th.classList.contains('no-sort')) return;

            th.classList.add('sortable');
            th.style.cursor = 'pointer';
            th.style.userSelect = 'none';

            if (!th.querySelector('.dt-sort-icon')) {
                const icon = document.createElement('i');
                icon.className = 'fas fa-sort dt-sort-icon';
                icon.classList.add('u-ml-6', 'u-fs-11', 'u-opacity-0-4');
                th.appendChild(icon);
            }

            th.addEventListener('click', function(e) {
                if (e.target.closest('input, button, a, select, form')) return;

                if (currentSortCol === colIndex) {
                    currentSortDir = (currentSortDir === 'asc') ? 'desc' : 'asc';
                } else {
                    currentSortCol = colIndex;
                    currentSortDir = 'asc';
                }

                headerCells.forEach((h, i) => {
                    const icon = h.querySelector('.dt-sort-icon');
                    h.classList.remove('sort-asc', 'sort-desc');
                    if (icon) {
                        icon.className = 'fas fa-sort dt-sort-icon';
                        icon.style.opacity = '0.4';
                    }

                    if (i === currentSortCol) {
                        h.classList.add('sort-' + currentSortDir);
                        if (icon) {
                            icon.className = 'fas fa-sort-' + (currentSortDir === 'asc' ? 'up' : 'down') + ' dt-sort-icon';
                            icon.style.opacity = '1';
                            icon.style.color = 'var(--primary)';
                        }
                    }
                });

                sortRows();
                render();
            });
        });

        function getCellValue(rowEl, colIdx) {
            const cells = rowEl.children;
            if (!cells[colIdx]) return '';
            const text = cells[colIdx].textContent.trim();

            // Portal date/datetime sorting across configured date/time formats (DD.MM.YYYY,
            // YYYY-MM-DD, DD/MM/YYYY, MM/DD/YYYY, YYYY年M月D日, 24h and 12h AM/PM).
            function to24h(hStr, ap) {
                let h = +(hStr || 0);
                if (ap) {
                    const upper = ap.toUpperCase();
                    if (upper === 'PM' && h < 12) h += 12;
                    else if (upper === 'AM' && h === 12) h = 0;
                }
                return h;
            }
            const isoMatch = text.match(/^(\d{4})[-./](\d{1,2})[-./](\d{1,2})(?:\s+(\d{1,2}):(\d{2})(?::(\d{2}))?(?:\s*(AM|PM))?)?$/i)
                || text.match(/^(\d{4})年(\d{1,2})月(\d{1,2})日(?:\s+(\d{1,2}):(\d{2})(?::(\d{2}))?(?:\s*(AM|PM))?)?$/i);
            if (isoMatch) {
                const [, y, m, d, h, mi, s, ap] = isoMatch;
                return new Date(+y, +m - 1, +d, to24h(h, ap), +(mi || 0), +(s || 0)).getTime();
            }
            const dotMatch = text.match(/^(\d{1,2})\.(\d{1,2})\.(\d{4})(?:\s+(\d{1,2}):(\d{2})(?::(\d{2}))?(?:\s*(AM|PM))?)?$/i);
            if (dotMatch) {
                const [, a, b, y, h, mi, s, ap] = dotMatch;
                const mdy = window.AIPBX_DATETIME_FORMAT && window.AIPBX_DATETIME_FORMAT.order === 'mdy';
                return new Date(+y, (mdy ? +a : +b) - 1, mdy ? +b : +a, to24h(h, ap), +(mi || 0), +(s || 0)).getTime();
            }
            const slashMatch = text.match(/^(\d{1,2})[\/\-](\d{1,2})[\/\-](\d{4})(?:\s+(\d{1,2}):(\d{2})(?::(\d{2}))?(?:\s*(AM|PM))?)?$/i);
            if (slashMatch) {
                const [, a, b, y, h, mi, s, ap] = slashMatch;
                const mdy = window.AIPBX_DATETIME_FORMAT && window.AIPBX_DATETIME_FORMAT.order === 'mdy';
                return new Date(+y, (mdy ? +a : +b) - 1, mdy ? +b : +a, to24h(h, ap), +(mi || 0), +(s || 0)).getTime();
            }

            const numClean = text.replace(/^#/, '').replace(/\s+/g, '').replace(/KB|MB|GB/i, '');
            if (numClean !== '' && !isNaN(numClean)) {
                return parseFloat(numClean);
            }
            return text;
        }

        function sortRows() {
            if (currentSortCol < 0) return;
            allRowData.sort((a, b) => {
                let valA = getCellValue(a.element, currentSortCol);
                let valB = getCellValue(b.element, currentSortCol);

                let comp = 0;
                if (typeof valA === 'number' && typeof valB === 'number') {
                    comp = valA - valB;
                } else {
                    comp = String(valA).localeCompare(String(valB), document.documentElement.lang || undefined, { numeric: true, sensitivity: 'base' });
                }
                return (currentSortDir === 'asc') ? comp : -comp;
            });

            allRowData.forEach(item => tbody.appendChild(item.element));
        }

        function filterRows() {
            const query = currentSearchQuery.trim().toLowerCase();
            allRowData.forEach(item => {
                if (!query) {
                    item.visible = true;
                } else {
                    item.visible = item.text.includes(query);
                }
            });
        }

        function render() {
            if (allRowData.length === 0) {
                infoEl.innerHTML = __('js.dt.no_results');
                navEl.innerHTML = '';
                return;
            }
            filterRows();
            const visibleItems = allRowData.filter(item => item.visible);

            // Handle empty search result row
            let emptyMsgRow = tbody.querySelector('.dt-no-match-row');
            if (visibleItems.length === 0) {
                allRowData.forEach(item => item.element.style.display = 'none');
                if (!emptyMsgRow) {
                    emptyMsgRow = document.createElement('tr');
                    emptyMsgRow.className = 'dt-no-match-row';
                    const colSpan = headerCells.length || 6;
                    emptyMsgRow.innerHTML = `<td colspan="${colSpan}" class="u-text-center u-p-24 u-muted u-fs-13"><i class="fas fa-search u-mr-6 u-opacity-0-6"></i> ${__('js.dt.no_match')}</td>`;
                    tbody.appendChild(emptyMsgRow);
                }
                emptyMsgRow.style.display = '';
                infoEl.innerHTML = __('js.dt.no_results');
                navEl.innerHTML = '';
                return;
            } else if (emptyMsgRow) {
                emptyMsgRow.style.display = 'none';
            }

            const total = visibleItems.length;
            const size = (pageSize <= 0) ? total : pageSize;
            const totalPages = Math.max(1, Math.ceil(total / size));

            if (currentPage > totalPages) currentPage = totalPages;
            if (currentPage < 1) currentPage = 1;

            const startIndex = (currentPage - 1) * size;
            const endIndex = Math.min(startIndex + size, total);

            // Hide all, show only active page items
            allRowData.forEach(item => item.element.style.display = 'none');
            for (let i = startIndex; i < endIndex; i++) {
                if (visibleItems[i]) visibleItems[i].element.style.display = '';
            }

            // Info Text
            if (currentSearchQuery.trim() !== '') {
                infoEl.innerHTML = __('js.dt.info_filtered', allRowData.length, total, startIndex + 1, endIndex);
            } else {
                infoEl.innerHTML = __('js.dt.info', total, startIndex + 1, endIndex);
            }

            // Render Pagination Buttons
            buildPaginationButtons(totalPages);
        }

        function buildPaginationButtons(totalPages) {
            navEl.innerHTML = '';
            if (totalPages <= 1) return;

            // Prev Button
            const prevBtn = document.createElement('button');
            prevBtn.className = 'dt-page-btn';
            prevBtn.type = 'button';
            prevBtn.innerHTML = '<i class="fas fa-chevron-left"></i>';
            prevBtn.disabled = (currentPage === 1);
            prevBtn.onclick = function(e) {
                e.preventDefault();
                if (currentPage > 1) {
                    currentPage--;
                    render();
                }
            };
            navEl.appendChild(prevBtn);

            // Numbered Buttons
            const maxVisibleButtons = 5;
            let startP = Math.max(1, currentPage - 2);
            let endP = Math.min(totalPages, startP + maxVisibleButtons - 1);
            if (endP - startP < maxVisibleButtons - 1) {
                startP = Math.max(1, endP - maxVisibleButtons + 1);
            }

            if (startP > 1) {
                navEl.appendChild(createPageBtn(1));
                if (startP > 2) {
                    const dots = document.createElement('span');
                    dots.style.padding = '0 4px';
                    dots.textContent = '...';
                    navEl.appendChild(dots);
                }
            }

            for (let p = startP; p <= endP; p++) {
                navEl.appendChild(createPageBtn(p));
            }

            if (endP < totalPages) {
                if (endP < totalPages - 1) {
                    const dots = document.createElement('span');
                    dots.style.padding = '0 4px';
                    dots.textContent = '...';
                    navEl.appendChild(dots);
                }
                navEl.appendChild(createPageBtn(totalPages));
            }

            // Next Button
            const nextBtn = document.createElement('button');
            nextBtn.className = 'dt-page-btn';
            nextBtn.type = 'button';
            nextBtn.innerHTML = '<i class="fas fa-chevron-right"></i>';
            nextBtn.disabled = (currentPage === totalPages);
            nextBtn.onclick = function(e) {
                e.preventDefault();
                if (currentPage < totalPages) {
                    currentPage++;
                    render();
                }
            };
            navEl.appendChild(nextBtn);
        }

        function createPageBtn(p) {
            const btn = document.createElement('button');
            btn.className = 'dt-page-btn' + (p === currentPage ? ' active' : '');
            btn.type = 'button';
            btn.textContent = p;
            btn.onclick = function(e) {
                e.preventDefault();
                currentPage = p;
                render();
            };
            return btn;
        }

        // Event Listeners
        searchInput.addEventListener('input', function() {
            currentSearchQuery = searchInput.value;
            currentPage = 1;
            render();
        });

        lengthSelect.addEventListener('change', function() {
            pageSize = parseInt(lengthSelect.value);
            currentPage = 1;
            render();
        });

        // Initial render
        render();
    }

    // Global Initializer Function
    window.enhanceAllDataTables = function(root) {
        const scope = (root && typeof root.querySelectorAll === 'function') ? root : document;
        const tables = scope.querySelectorAll('table.data-table, table.portal-table');
        tables.forEach(table => initTableEnhancer(table));
        if (typeof window.mergeTabHeaderIntoTableToolbar === 'function') {
            window.mergeTabHeaderIntoTableToolbar(scope);
        }
    };

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', window.enhanceAllDataTables);
    } else {
        window.enhanceAllDataTables();
    }
    document.addEventListener('spa:pageLoaded', window.enhanceAllDataTables);
})();
