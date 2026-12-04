/**
 * FinSmart - Transaction History Read-Only REST API Integration (Phase 5.4 - Module 1)
 *
 * Progressively connects customer/transactions.php (#transactionsSectionRoot) to GET /api/v1/transactions.php
 * via window.FinSmartAPI.transactions.list(), preserving filters, pagination, detail modal,
 * receipt links, and PHP/CSV export fallback.
 */

(function (global) {
    'use strict';

    function formatBdt(amount) {
        const num = Number(amount) || 0;
        const prefix = num < 0 ? '-৳' : '৳';
        return prefix + Math.abs(num).toLocaleString('en-US', {
            minimumFractionDigits: 2,
            maximumFractionDigits: 2,
        }) + ' BDT';
    }

    function formatDateTimeMDYHi(dtStr, withSeconds) {
        if (!dtStr) return '';
        const dt = new Date(String(dtStr).replace(' ', 'T'));
        if (Number.isNaN(dt.getTime())) return String(dtStr);
        const months = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
        const hh = String(dt.getHours()).padStart(2, '0');
        const mm = String(dt.getMinutes()).padStart(2, '0');
        const ss = String(dt.getSeconds()).padStart(2, '0');
        const timePart = withSeconds ? `${hh}:${mm}:${ss}` : `${hh}:${mm}`;
        return `${months[dt.getMonth()]} ${String(dt.getDate()).padStart(2, '0')}, ${dt.getFullYear()} ${timePart}`;
    }

    function showFeedback(el, type, message) {
        if (!el) return;
        el.className = `alert alert-${type} border-0 small py-2 mb-3`;
        el.textContent = String(message || '');
    }

    function hideFeedback(el) {
        if (!el) return;
        el.className = 'd-none';
        el.textContent = '';
    }

    function buildStatusBadge(status) {
        const map = {
            completed: 'bg-success-subtle text-success border border-success-subtle',
            pending: 'bg-warning-subtle text-warning-emphasis border border-warning-subtle',
            failed: 'bg-danger-subtle text-danger border border-danger-subtle',
            reversed: 'bg-secondary-subtle text-secondary border border-secondary-subtle',
        };
        const key = String(status || 'pending');
        const cls = map[key] || 'bg-secondary-subtle text-secondary';
        const span = document.createElement('span');
        span.className = `badge rounded-pill px-2 py-1 fw-medium ${cls}`;
        span.textContent = key.charAt(0).toUpperCase() + key.slice(1).replace(/_/g, ' ');
        return span;
    }

    function initTransactionsIntegration() {
        const API = global.FinSmartAPI;
        const root = document.getElementById('transactionsSectionRoot');
        if (!API || !API.transactions || !root || typeof document === 'undefined') {
            return;
        }

        const baseMeta = document.querySelector('meta[name="base-url"]');
        const baseUrl = (baseMeta ? baseMeta.getAttribute('content') || '' : '').replace(/\/+$/, '');
        const customerName = root.dataset.customerName || 'Customer';

        const feedbackEl = document.getElementById('transactionsApiFeedback');
        const filterForm = document.getElementById('txnFilterForm');
        const qInput = document.getElementById('txnFilterQuery');
        const accountSelect = document.getElementById('txnFilterAccount');
        const typeSelect = document.getElementById('txnFilterType');
        const statusSelect = document.getElementById('txnFilterStatus');
        const dateFromInput = document.getElementById('txnFilterDateFrom');
        const dateToInput = document.getElementById('txnFilterDateTo');

        const countSummaryEl = document.getElementById('txnCountSummary');
        const resetBtn = document.getElementById('txnResetBtn');
        const exportCsvLink = document.getElementById('txnExportCsvLink');
        const tbody = document.getElementById('txnHistoryTbody');
        const paginationWrapper = document.getElementById('txnPaginationWrapper');
        const modalEl = document.getElementById('txnDetailsModal');

        function readFilters(pageNum) {
            const filters = {
                q: qInput ? qInput.value.trim() : '',
                account_id: accountSelect ? accountSelect.value.trim() : '',
                type: typeSelect ? typeSelect.value.trim() : '',
                status: statusSelect ? statusSelect.value.trim() : '',
                date_from: dateFromInput ? dateFromInput.value.trim() : '',
                date_to: dateToInput ? dateToInput.value.trim() : '',
                page: pageNum || 1,
                per_page: 15,
            };
            return filters;
        }

        function buildQueryParams(filters) {
            const params = new URLSearchParams();
            if (filters.account_id) params.set('account_id', filters.account_id);
            if (filters.type) params.set('type', filters.type);
            if (filters.status) params.set('status', filters.status);
            if (filters.q) params.set('q', filters.q);
            if (filters.date_from) params.set('date_from', filters.date_from);
            if (filters.date_to) params.set('date_to', filters.date_to);
            if (filters.page && filters.page > 1) params.set('page', String(filters.page));
            return params;
        }

        function updateLinksAndUrl(filters) {
            if (exportCsvLink) {
                const expParams = new URLSearchParams({
                    account_id: filters.account_id || '',
                    type: filters.type || '',
                    status: filters.status || '',
                    q: filters.q || '',
                    date_from: filters.date_from || '',
                    date_to: filters.date_to || '',
                });
                exportCsvLink.setAttribute('href', `${baseUrl}/transactions/export_csv.php?${expParams.toString()}`);
            }

            if (global.history && typeof global.history.replaceState === 'function') {
                const urlParams = buildQueryParams(filters);
                const qs = urlParams.toString();
                global.history.replaceState(
                    null,
                    '',
                    `${global.location.pathname}${qs ? `?${qs}` : ''}`
                );
            }
        }

        function openDetailsFromPayload(rawJson) {
            if (!rawJson || !modalEl || !global.bootstrap) return;
            const d = JSON.parse(rawJson);
            const setText = (id, val) => {
                const el = document.getElementById(id);
                if (el) el.textContent = val;
            };
            setText('modalTxnId', `#${d.id} (${d.reference_no})`);
            setText('modalTxnRef', d.reference_no);
            setText('modalTxnDate', d.date);
            setText('modalTxnType', d.type);
            setText('modalTxnAmount', d.amount);
            setText('modalTxnStatus', d.status);
            setText('modalTxnCategory', d.category);
            setText('modalTxnFraud', d.fraud_status);
            setText('modalTxnSender', d.sender);
            setText('modalTxnReceiver', d.receiver);
            setText('modalTxnBalBefore', d.balance_before);
            setText('modalTxnBalAfter', d.balance_after);
            setText('modalTxnDesc', d.description);
            const receiptLink = document.getElementById('modalReceiptLink');
            if (receiptLink) receiptLink.setAttribute('href', d.receipt_url);
            global.bootstrap.Modal.getOrCreateInstance(modalEl).show();
        }

        function buildDetailPayload(t) {
            const primaryLabel = `${customerName} (${String(t.account_number || '')})`;
            const cp = t.counterparty || null;
            let senderLabel;
            let receiverLabel;

            if (t.transaction_type === 'deposit') {
                senderLabel = 'FinSmart / Deposit';
                receiverLabel = primaryLabel;
            } else if (t.transaction_type === 'received') {
                senderLabel = cp && cp.account_number
                    ? `${cp.holder_name || 'External'} (${cp.account_number})`
                    : 'External Account';
                receiverLabel = primaryLabel;
            } else {
                senderLabel = primaryLabel;
                receiverLabel = cp && cp.account_number
                    ? `${cp.holder_name || 'External'} (${cp.account_number})`
                    : 'External / Withdrawal';
            }

            const statusStr = String(t.status || '');
            const typeLabel = String(t.type_label || t.transaction_type || '');
            const receiptUrl = `${baseUrl}/receipts/view.php?ref=${encodeURIComponent(String(t.reference_no || ''))}`;

            return {
                senderLabel,
                receiverLabel,
                typeLabel,
                receiptUrl,
                payload: {
                    id: Number(t.id),
                    reference_no: String(t.reference_no || ''),
                    date: formatDateTimeMDYHi(t.created_at, true),
                    type: typeLabel,
                    category: String(t.category || ''),
                    sender: senderLabel,
                    receiver: receiverLabel,
                    amount: formatBdt(t.amount),
                    balance_before: formatBdt(t.balance_before),
                    balance_after: formatBdt(t.balance_after),
                    status: statusStr ? statusStr.charAt(0).toUpperCase() + statusStr.slice(1) : '',
                    fraud_status: String(t.fraud_status_label || t.fraud_risk_status || ''),
                    description: t.description ? String(t.description) : '—',
                    receipt_url: receiptUrl,
                },
            };
        }

        function renderRows(transactions) {
            if (!tbody) return;
            tbody.textContent = '';

            if (!Array.isArray(transactions) || transactions.length === 0) {
                const tr = document.createElement('tr');
                const td = document.createElement('td');
                td.colSpan = 9;
                td.className = 'text-center text-muted py-4';
                td.textContent = 'No matching transactions found.';
                tr.appendChild(td);
                tbody.appendChild(tr);
                return;
            }

            transactions.forEach((t) => {
                const isCredit = t.direction === 'credit' || t.transaction_type === 'deposit' || t.transaction_type === 'received';
                const built = buildDetailPayload(t);
                const payloadJson = JSON.stringify(built.payload);

                const tr = document.createElement('tr');
                tr.className = 'txn-clickable-row';
                tr.style.cursor = 'pointer';
                tr.setAttribute('data-txn', payloadJson);
                tr.dataset.dynamicDetails = '1';

                const tdId = document.createElement('td');
                const idDiv = document.createElement('div');
                idDiv.className = 'font-mono fw-semibold text-primary';
                idDiv.textContent = `#${Number(t.id)}`;
                const refDiv = document.createElement('div');
                refDiv.className = 'font-mono text-muted';
                refDiv.style.fontSize = '0.72rem';
                refDiv.textContent = String(t.reference_no || '');
                tdId.appendChild(idDiv);
                tdId.appendChild(refDiv);

                const tdDate = document.createElement('td');
                tdDate.className = 'text-muted text-nowrap';
                tdDate.textContent = formatDateTimeMDYHi(t.created_at, false);

                const tdType = document.createElement('td');
                const typeDiv = document.createElement('div');
                typeDiv.className = 'fw-semibold text-dark';
                typeDiv.textContent = built.typeLabel;
                const descDiv = document.createElement('div');
                descDiv.className = 'text-muted text-truncate';
                descDiv.style.maxWidth = '160px';
                descDiv.style.fontSize = '0.75rem';
                descDiv.textContent = t.description ? String(t.description) : '—';
                tdType.appendChild(typeDiv);
                tdType.appendChild(descDiv);

                const tdSender = document.createElement('td');
                tdSender.textContent = built.senderLabel;

                const tdReceiver = document.createElement('td');
                tdReceiver.textContent = built.receiverLabel;

                const tdCat = document.createElement('td');
                const catBadge = document.createElement('span');
                catBadge.className = 'badge bg-light text-dark border';
                catBadge.textContent = String(t.category || '');
                tdCat.appendChild(catBadge);

                const tdAmt = document.createElement('td');
                tdAmt.className = `text-end fw-bold text-nowrap ${isCredit ? 'text-success' : 'text-danger'}`;
                tdAmt.textContent = String(t.formatted_amount || `${isCredit ? '+' : '-'}${formatBdt(t.amount)}`);

                const tdStatus = document.createElement('td');
                tdStatus.appendChild(buildStatusBadge(t.status));

                const tdActions = document.createElement('td');
                tdActions.className = 'text-end text-nowrap';
                const detailsBtn = document.createElement('button');
                detailsBtn.type = 'button';
                detailsBtn.className = 'btn btn-sm btn-light border rounded-pill px-2 py-0 me-1 btn-txn-details';
                detailsBtn.setAttribute('data-txn', payloadJson);
                detailsBtn.dataset.dynamicDetails = '1';
                detailsBtn.textContent = 'Details';

                const receiptLink = document.createElement('a');
                receiptLink.href = built.receiptUrl;
                receiptLink.className = 'btn btn-sm btn-outline-primary rounded-pill px-2 py-0';
                receiptLink.textContent = 'Receipt';

                tdActions.appendChild(detailsBtn);
                tdActions.appendChild(receiptLink);

                tr.appendChild(tdId);
                tr.appendChild(tdDate);
                tr.appendChild(tdType);
                tr.appendChild(tdSender);
                tr.appendChild(tdReceiver);
                tr.appendChild(tdCat);
                tr.appendChild(tdAmt);
                tr.appendChild(tdStatus);
                tr.appendChild(tdActions);
                tbody.appendChild(tr);
            });
        }

        function renderPagination(pagination, filters) {
            if (!paginationWrapper) return;
            paginationWrapper.textContent = '';

            const curPage = Number(pagination.page || 1);
            const totalPages = Number(pagination.total_pages || 1);
            if (totalPages <= 1) return;

            const nav = document.createElement('nav');
            nav.className = 'mt-4';
            const ul = document.createElement('ul');
            ul.className = 'pagination pagination-sm justify-content-center mb-0';

            for (let p = 1; p <= totalPages; p++) {
                const li = document.createElement('li');
                li.className = `page-item ${p === curPage ? 'active' : ''}`;
                const a = document.createElement('a');
                a.className = 'page-link';
                const pParams = buildQueryParams({ ...filters, page: p });
                if (p === 1) pParams.set('page', '1');
                a.href = `?${pParams.toString()}`;
                a.dataset.page = String(p);
                a.textContent = String(p);
                li.appendChild(a);
                ul.appendChild(li);
            }

            nav.appendChild(ul);
            paginationWrapper.appendChild(nav);
        }

        function updateCountSummary(shownCount, totalRecords) {
            if (!countSummaryEl) return;
            countSummaryEl.textContent = '';
            countSummaryEl.appendChild(document.createTextNode('Showing '));
            const s1 = document.createElement('strong');
            s1.textContent = String(shownCount);
            countSummaryEl.appendChild(s1);
            countSummaryEl.appendChild(document.createTextNode(' of '));
            const s2 = document.createElement('strong');
            s2.textContent = String(totalRecords);
            countSummaryEl.appendChild(s2);
            countSummaryEl.appendChild(document.createTextNode(' transaction(s) • Click any row for full details'));
        }

        async function loadTransactions(pageNum) {
            hideFeedback(feedbackEl);
            const filters = readFilters(pageNum);
            const query = { page: filters.page, per_page: filters.per_page };
            if (filters.q) query.q = filters.q;
            if (filters.account_id) query.account_id = Number(filters.account_id);
            if (filters.type) query.type = filters.type;
            if (filters.status) query.status = filters.status;
            if (filters.date_from) query.date_from = filters.date_from;
            if (filters.date_to) query.date_to = filters.date_to;

            const res = await API.transactions.list(query);
            const data = res || {};
            const items = Array.isArray(data.transactions) ? data.transactions : [];
            const pagination = data.pagination || { page: filters.page, total_records: items.length, total_pages: 1 };

            root.dataset.currentPage = String(pagination.page || 1);
            renderRows(items);
            renderPagination(pagination, filters);
            updateCountSummary(items.length, Number(pagination.total_records || items.length));
            updateLinksAndUrl(filters);
        }

        if (tbody) {
            tbody.addEventListener('click', (e) => {
                if (e.target.closest('a')) return;
                const btn = e.target.closest('.btn-txn-details');
                if (btn) {
                    if (btn.dataset.dynamicDetails === '1') {
                        e.stopPropagation();
                        openDetailsFromPayload(btn.getAttribute('data-txn'));
                    }
                    return;
                }
                const row = e.target.closest('tr.txn-clickable-row');
                if (row && row.dataset.dynamicDetails === '1') {
                    openDetailsFromPayload(row.getAttribute('data-txn'));
                }
            });
        }

        if (filterForm) {
            filterForm.addEventListener('submit', async (e) => {
                e.preventDefault();
                try {
                    await loadTransactions(1);
                } catch (err) {
                    const msg = err && err.message ? err.message : 'Unable to filter transactions.';
                    showFeedback(feedbackEl, 'danger', msg);
                }
            });
        }

        if (resetBtn) {
            resetBtn.addEventListener('click', async (e) => {
                if (e.metaKey || e.ctrlKey || e.shiftKey || e.altKey || e.button !== 0) return;
                e.preventDefault();
                if (qInput) qInput.value = '';
                if (accountSelect) accountSelect.value = '';
                if (typeSelect) typeSelect.value = '';
                if (statusSelect) statusSelect.value = '';
                if (dateFromInput) dateFromInput.value = '';
                if (dateToInput) dateToInput.value = '';
                try {
                    await loadTransactions(1);
                } catch (err) {
                    const msg = err && err.message ? err.message : 'Unable to reset transaction list.';
                    showFeedback(feedbackEl, 'danger', msg);
                }
            });
        }

        if (paginationWrapper) {
            paginationWrapper.addEventListener('click', async (e) => {
                if (e.metaKey || e.ctrlKey || e.shiftKey || e.altKey || e.button !== 0) return;
                const link = e.target.closest('a[data-page]');
                if (!link) return;
                e.preventDefault();
                const targetPage = Number(link.dataset.page || 1);
                if (!Number.isInteger(targetPage) || targetPage < 1) return;
                try {
                    await loadTransactions(targetPage);
                } catch (err) {
                    const msg = err && err.message ? err.message : 'Unable to load requested transaction page.';
                    showFeedback(feedbackEl, 'danger', msg);
                }
            });
        }
    }

    if (typeof document !== 'undefined') {
        if (document.readyState === 'loading') {
            document.addEventListener('DOMContentLoaded', initTransactionsIntegration);
        } else {
            initTransactionsIntegration();
        }
    }

    if (typeof module !== 'undefined' && module.exports) {
        module.exports = { initTransactionsIntegration };
    }
}(typeof window !== 'undefined' ? window : globalThis));
