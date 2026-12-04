/**
 * FinSmart - Scheduled Transfers Frontend REST API Integration (Phase 5.3 - Module 3)
 *
 * Progressively connects customer/scheduled.php (#scheduledSectionRoot)
 * to /api/v1/scheduled-transfers.php via window.FinSmartAPI while keeping native PHP POST forms
 * as fallback.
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

    function formatDateMDY(ymd) {
        if (!ymd) return '';
        const dt = new Date(`${ymd}T00:00:00`);
        if (Number.isNaN(dt.getTime())) return String(ymd);
        const months = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
        return `${months[dt.getMonth()]} ${String(dt.getDate()).padStart(2, '0')}, ${dt.getFullYear()}`;
    }

    function formatDateTimeMDHi(dtStr) {
        if (!dtStr) return '';
        const dt = new Date(String(dtStr).replace(' ', 'T'));
        if (Number.isNaN(dt.getTime())) return String(dtStr);
        const months = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
        const hh = String(dt.getHours()).padStart(2, '0');
        const mm = String(dt.getMinutes()).padStart(2, '0');
        return `${months[dt.getMonth()]} ${String(dt.getDate()).padStart(2, '0')}, ${hh}:${mm}`;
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

    function setFormBusy(form, busy, busyLabel) {
        if (!form) return;
        form.dataset.submitting = busy ? '1' : '0';
        form.querySelectorAll('button[type="submit"], input[type="submit"]').forEach((btn) => {
            if (busy) {
                if (typeof btn.dataset.originalHtml === 'undefined') {
                    btn.dataset.originalHtml = btn.innerHTML;
                }
                btn.disabled = true;
                if (busyLabel) {
                    btn.textContent = busyLabel;
                }
            } else {
                btn.disabled = false;
                if (typeof btn.dataset.originalHtml !== 'undefined') {
                    btn.innerHTML = btn.dataset.originalHtml;
                }
            }
        });
    }

    function buildStatusBadge(statusDisplay) {
        const map = {
            active: 'bg-success-subtle text-success border border-success-subtle',
            completed: 'bg-success-subtle text-success border border-success-subtle',
            pending: 'bg-warning-subtle text-warning-emphasis border border-warning-subtle',
            paused: 'bg-secondary-subtle text-secondary border border-secondary-subtle',
            failed: 'bg-danger-subtle text-danger border border-danger-subtle',
            cancelled: 'bg-secondary-subtle text-secondary border border-secondary-subtle',
        };
        const cls = map[statusDisplay] || 'bg-secondary-subtle text-secondary';
        const label = statusDisplay.charAt(0).toUpperCase() + statusDisplay.slice(1).replace(/_/g, ' ');
        const span = document.createElement('span');
        span.className = `badge rounded-pill px-2 py-1 fw-medium ${cls}`;
        span.textContent = label;
        return span;
    }

    function initScheduledTransfersIntegration() {
        const API = global.FinSmartAPI;
        const root = document.getElementById('scheduledSectionRoot');
        if (!API || !API.scheduledTransfers || !root || typeof document === 'undefined') {
            return;
        }

        let currentFilter = root.dataset.filterStatus || 'all';

        const feedbackEl = document.getElementById('scheduledApiFeedback');
        const activeCountEl = document.getElementById('scheduledActiveCount');
        const pendingAmountEl = document.getElementById('scheduledPendingAmount');
        const completedCountEl = document.getElementById('scheduledCompletedCount');
        const cancelledCountEl = document.getElementById('scheduledCancelledCount');
        const failedCountEl = document.getElementById('scheduledFailedCount');
        const filterGroup = document.getElementById('scheduledFilterGroup');
        const tbody = document.getElementById('scheduledTransfersTbody');

        const createForm = document.getElementById('scheduleTransferForm');
        const fromAccountSelect = document.getElementById('from_account_id');
        const toAccountInput = document.getElementById('to_account_number');
        const amountInput = document.getElementById('sched_amount');
        const categorySelect = document.getElementById('sched_category');
        const nextRunDateInput = document.getElementById('next_run_date');
        const frequencySelect = document.getElementById('sched_frequency');
        const descriptionInput = document.getElementById('sched_description');
        const lookupResult = document.getElementById('accountLookupResult');

        function getFallbackCsrfToken() {
            const existing = root.querySelector('input[name="csrf_token"]');
            return existing ? existing.value : '';
        }

        function getAccountBalance(accountId) {
            if (!fromAccountSelect) return null;
            const opt = fromAccountSelect.querySelector(`option[value="${Number(accountId)}"]`);
            if (!opt || typeof opt.dataset.balance === 'undefined') return null;
            const val = Number(opt.dataset.balance);
            return Number.isFinite(val) ? val : null;
        }

        function createHiddenForm(actionName, schedId, csrfToken, extraFields, opts) {
            const form = document.createElement('form');
            form.method = 'POST';
            form.className = `m-0 ${opts.formClass || ''}`.trim();
            form.dataset.scheduleId = String(schedId);
            if (opts.confirmText) {
                form.classList.add('needs-confirm');
                form.setAttribute('data-confirm', opts.confirmText);
                form.dataset.dynamicConfirm = '1';
            }
            if (opts.newStatus) {
                form.dataset.newStatus = opts.newStatus;
            }

            if (csrfToken) {
                const csrfIn = document.createElement('input');
                csrfIn.type = 'hidden';
                csrfIn.name = 'csrf_token';
                csrfIn.value = csrfToken;
                form.appendChild(csrfIn);
            }

            const pairs = [
                ['action', actionName],
                ['schedule_id', String(schedId)],
                ...(extraFields || []),
            ];
            pairs.forEach(([name, value]) => {
                const hidden = document.createElement('input');
                hidden.type = 'hidden';
                hidden.name = name;
                hidden.value = value;
                form.appendChild(hidden);
            });

            const btn = document.createElement('button');
            btn.type = 'submit';
            btn.className = opts.btnClass;
            if (opts.title) {
                btn.title = opts.title;
            }
            if (opts.iconClass) {
                const ic = document.createElement('i');
                ic.className = opts.iconClass;
                btn.appendChild(ic);
            } else {
                btn.textContent = opts.label || '';
            }
            form.appendChild(btn);
            return form;
        }

        function renderSummary(summary) {
            if (!summary || typeof summary !== 'object') return;
            const counts = summary.status_counts || {};
            if (activeCountEl) activeCountEl.textContent = String(Number(counts.active || 0));
            if (pendingAmountEl) pendingAmountEl.textContent = `Total queued: ${formatBdt(summary.pending_amount || 0)}`;
            if (completedCountEl) completedCountEl.textContent = String(Number(counts.completed || 0));
            if (cancelledCountEl) cancelledCountEl.textContent = String(Number(counts.cancelled || 0));
            if (failedCountEl) {
                const failedCount = Number(counts.failed || 0);
                failedCountEl.textContent = String(failedCount);
                failedCountEl.classList.toggle('text-danger', failedCount > 0);
                failedCountEl.classList.toggle('text-dark', failedCount <= 0);
            }
        }

        function renderRows(schedules) {
            if (!tbody) return;
            tbody.textContent = '';

            if (!Array.isArray(schedules) || schedules.length === 0) {
                const tr = document.createElement('tr');
                const td = document.createElement('td');
                td.colSpan = 5;
                td.className = 'text-center text-muted py-5';
                td.textContent = 'No scheduled transfers found for this filter.';
                tr.appendChild(td);
                tbody.appendChild(tr);
                return;
            }

            const csrfToken = getFallbackCsrfToken();

            schedules.forEach((s) => {
                const tr = document.createElement('tr');
                tr.dataset.scheduleId = String(s.id);

                // Col 1: Scheduled Date & Frequency
                const tdDate = document.createElement('td');
                const dateDiv = document.createElement('div');
                dateDiv.className = 'fw-semibold text-dark';
                dateDiv.textContent = formatDateMDY(s.next_run_date);

                const freqWrap = document.createElement('div');
                freqWrap.className = 'text-muted';
                freqWrap.style.fontSize = '0.76rem';
                const freqBadge = document.createElement('span');
                freqBadge.className = 'badge bg-light text-dark border';
                const freqStr = String(s.frequency || 'once');
                freqBadge.textContent = freqStr === 'once' ? 'One-Time' : freqStr.charAt(0).toUpperCase() + freqStr.slice(1);
                freqWrap.appendChild(freqBadge);
                if (s.last_run_at) {
                    freqWrap.appendChild(document.createTextNode(` • Last run: ${formatDateTimeMDHi(s.last_run_at)}`));
                }
                tdDate.appendChild(dateDiv);
                tdDate.appendChild(freqWrap);

                // Col 2: Recipient & Route
                const tdRecipient = document.createElement('td');
                const nameDiv = document.createElement('div');
                nameDiv.className = 'fw-semibold text-dark';
                nameDiv.textContent = String(s.recipient_name || '');

                const routeDiv = document.createElement('div');
                routeDiv.className = 'font-mono text-muted';
                routeDiv.style.fontSize = '0.76rem';
                routeDiv.appendChild(document.createTextNode(`From ${String(s.from_account_number || '')} → `));
                const toStrong = document.createElement('strong');
                toStrong.textContent = String(s.to_account_number || '');
                routeDiv.appendChild(toStrong);

                const descDiv = document.createElement('div');
                descDiv.className = 'text-muted';
                descDiv.style.fontSize = '0.76rem';
                descDiv.textContent = s.description ? String(s.description) : 'Scheduled Bank Transfer';

                tdRecipient.appendChild(nameDiv);
                tdRecipient.appendChild(routeDiv);
                tdRecipient.appendChild(descDiv);

                if (s.status === 'failed' && s.failure_reason) {
                    const failDiv = document.createElement('div');
                    failDiv.className = 'text-danger mt-1';
                    failDiv.style.fontSize = '0.75rem';
                    const failIcon = document.createElement('i');
                    failIcon.className = 'bi bi-exclamation-circle me-1';
                    failDiv.appendChild(failIcon);
                    failDiv.appendChild(document.createTextNode(String(s.failure_reason)));
                    tdRecipient.appendChild(failDiv);
                }

                // Col 3: Amount & Category
                const tdAmount = document.createElement('td');
                const amtDiv = document.createElement('div');
                amtDiv.className = 'fw-bold text-dark';
                amtDiv.textContent = formatBdt(s.amount);

                const catDiv = document.createElement('div');
                const catBadge = document.createElement('span');
                catBadge.className = 'badge bg-light text-dark border';
                catBadge.textContent = String(s.category || 'Bills');
                catDiv.appendChild(catBadge);

                tdAmount.appendChild(amtDiv);
                tdAmount.appendChild(catDiv);

                const srcBal = getAccountBalance(s.from_account_id);
                if (s.status === 'active' && srcBal !== null && srcBal < Number(s.amount || 0)) {
                    const lowDiv = document.createElement('div');
                    lowDiv.className = 'text-warning-emphasis mt-1';
                    lowDiv.style.fontSize = '0.72rem';
                    lowDiv.title = 'Source account balance is currently below this scheduled amount';
                    const lowIcon = document.createElement('i');
                    lowIcon.className = 'bi bi-exclamation-triangle me-1';
                    lowDiv.appendChild(lowIcon);
                    lowDiv.appendChild(document.createTextNode('Low balance now'));
                    tdAmount.appendChild(lowDiv);
                }

                // Col 4: Status Badge
                const tdStatus = document.createElement('td');
                const statusDisplay = s.status === 'active'
                    ? (s.frequency === 'once' ? 'pending' : 'active')
                    : String(s.status || '');
                tdStatus.appendChild(buildStatusBadge(statusDisplay));

                // Col 5: Actions
                const tdActions = document.createElement('td');
                tdActions.className = 'text-end';
                const actionWrap = document.createElement('div');
                actionWrap.className = 'd-inline-flex gap-1 flex-wrap justify-content-end';

                if (s.status === 'active' || s.status === 'paused') {
                    if (s.frequency !== 'once') {
                        const nextState = s.status === 'active' ? 'paused' : 'active';
                        actionWrap.appendChild(createHiddenForm(
                            'toggle_schedule',
                            s.id,
                            csrfToken,
                            [['new_status', nextState]],
                            {
                                formClass: 'schedule-toggle-form',
                                newStatus: nextState,
                                btnClass: 'btn btn-sm btn-light border',
                                label: s.status === 'active' ? 'Pause' : 'Resume',
                            }
                        ));
                    }
                    actionWrap.appendChild(createHiddenForm(
                        'cancel_schedule',
                        s.id,
                        csrfToken,
                        [],
                        {
                            formClass: 'schedule-cancel-form',
                            confirmText: 'Cancel this pending scheduled transfer?',
                            btnClass: 'btn btn-sm btn-outline-danger',
                            label: 'Cancel',
                        }
                    ));
                } else {
                    actionWrap.appendChild(createHiddenForm(
                        'delete_schedule',
                        s.id,
                        csrfToken,
                        [],
                        {
                            formClass: 'schedule-delete-form',
                            confirmText: 'Remove this historical schedule record?',
                            btnClass: 'btn btn-sm btn-outline-secondary',
                            title: 'Remove from history',
                            iconClass: 'bi bi-trash',
                        }
                    ));
                }

                tdActions.appendChild(actionWrap);

                tr.appendChild(tdDate);
                tr.appendChild(tdRecipient);
                tr.appendChild(tdAmount);
                tr.appendChild(tdStatus);
                tr.appendChild(tdActions);
                tbody.appendChild(tr);
            });
        }

        function updateFilterButtons(activeFilter) {
            if (!filterGroup) return;
            filterGroup.querySelectorAll('a[data-filter-status]').forEach((link) => {
                const isCur = link.dataset.filterStatus === activeFilter;
                link.classList.toggle('btn-primary', isCur);
                link.classList.toggle('btn-outline-secondary', !isCur);
            });
        }

        async function refreshSchedules(filterOverride) {
            const targetFilter = filterOverride || currentFilter;
            const params = targetFilter && targetFilter !== 'all' ? { status: targetFilter } : undefined;
            const res = await API.scheduledTransfers.list(params);
            const data = res || {};
            currentFilter = targetFilter;
            root.dataset.filterStatus = currentFilter;
            renderSummary(data.summary);
            renderRows(data.scheduled_transfers);
            updateFilterButtons(currentFilter);
        }

        if (filterGroup) {
            filterGroup.addEventListener('click', async (e) => {
                if (e.metaKey || e.ctrlKey || e.shiftKey || e.altKey || e.button !== 0) return;
                const link = e.target.closest('a[data-filter-status]');
                if (!link) return;
                e.preventDefault();
                const nextFilter = link.dataset.filterStatus || 'all';
                hideFeedback(feedbackEl);
                try {
                    await refreshSchedules(nextFilter);
                    if (global.history && typeof global.history.replaceState === 'function') {
                        const url = new URL(global.location.href);
                        if (nextFilter === 'all') {
                            url.searchParams.delete('status');
                        } else {
                            url.searchParams.set('status', nextFilter);
                        }
                        global.history.replaceState(null, '', url.pathname + url.search);
                    }
                } catch (err) {
                    const msg = err && err.message ? err.message : 'Unable to filter scheduled transfers.';
                    showFeedback(feedbackEl, 'danger', msg);
                }
            });
        }

        if (createForm) {
            createForm.addEventListener('submit', async (e) => {
                if (e.defaultPrevented) return;
                e.preventDefault();
                if (createForm.dataset.submitting === '1') return;

                hideFeedback(feedbackEl);

                const payload = {
                    from_account_id: Number(fromAccountSelect ? fromAccountSelect.value : 0),
                    to_account_number: (toAccountInput ? toAccountInput.value : '').trim().toUpperCase(),
                    amount: Number(amountInput ? amountInput.value : 0),
                    category: (categorySelect ? categorySelect.value : 'Bills').trim(),
                    next_run_date: (nextRunDateInput ? nextRunDateInput.value : '').trim(),
                    frequency: (frequencySelect ? frequencySelect.value : 'once').trim(),
                    description: (descriptionInput ? descriptionInput.value : '').trim(),
                };

                setFormBusy(createForm, true, 'Scheduling...');
                try {
                    const res = await API.scheduledTransfers.create(payload);
                    const data = res || {};
                    const sched = data.scheduled_transfer || {};

                    createForm.reset();
                    if (lookupResult) {
                        lookupResult.replaceChildren();
                    }

                    await refreshSchedules(currentFilter);

                    let msg = `Transfer of ${formatBdt(sched.amount || payload.amount)} to ${sched.recipient_name || 'Recipient'} (${sched.to_account_number || payload.to_account_number}) scheduled for ${sched.next_run_date || payload.next_run_date}.`;
                    if (data.insufficient_balance_note) {
                        msg += ' Note: Your current balance is below the scheduled amount; sufficient funds will be required at execution time.';
                    }
                    showFeedback(feedbackEl, 'success', msg);
                } catch (err) {
                    const msg = err && err.message ? err.message : 'Could not schedule transfer.';
                    showFeedback(feedbackEl, 'danger', msg);
                } finally {
                    setFormBusy(createForm, false);
                }
            });
        }

        root.addEventListener('submit', async (e) => {
            const toggleForm = e.target.closest('form.schedule-toggle-form');
            const cancelForm = e.target.closest('form.schedule-cancel-form');
            const deleteForm = e.target.closest('form.schedule-delete-form');
            const targetForm = toggleForm || cancelForm || deleteForm;
            if (!targetForm) return;

            if (e.defaultPrevented) return;

            if (targetForm.dataset.dynamicConfirm === '1' && targetForm.classList.contains('needs-confirm')) {
                const confirmMsg = targetForm.getAttribute('data-confirm') || 'Are you sure you want to proceed?';
                if (!global.confirm(confirmMsg)) {
                    e.preventDefault();
                    return;
                }
            }

            e.preventDefault();
            if (targetForm.dataset.submitting === '1') return;

            hideFeedback(feedbackEl);

            const idInput = targetForm.querySelector('input[name="schedule_id"]');
            const schedId = Number(targetForm.dataset.scheduleId || (idInput ? idInput.value : 0));
            if (!Number.isInteger(schedId) || schedId <= 0) {
                showFeedback(feedbackEl, 'danger', 'Invalid scheduled transfer identifier.');
                return;
            }

            setFormBusy(targetForm, true);
            try {
                if (toggleForm) {
                    const statusIn = toggleForm.querySelector('input[name="new_status"]');
                    const newStatus = (toggleForm.dataset.newStatus || (statusIn ? statusIn.value : 'paused')).trim();
                    if (newStatus === 'paused') {
                        await API.scheduledTransfers.pause(schedId);
                    } else {
                        await API.scheduledTransfers.resume(schedId);
                    }
                    await refreshSchedules(currentFilter);
                    showFeedback(feedbackEl, 'info', `Recurring transfer status updated to ${newStatus}.`);
                } else if (cancelForm) {
                    await API.scheduledTransfers.cancel(schedId);
                    await refreshSchedules(currentFilter);
                    showFeedback(feedbackEl, 'info', 'Scheduled transfer cancelled.');
                } else if (deleteForm) {
                    await API.scheduledTransfers.remove(schedId);
                    await refreshSchedules(currentFilter);
                    showFeedback(feedbackEl, 'info', 'Completed/cancelled scheduled transfer record removed.');
                }
            } catch (err) {
                const msg = err && err.message ? err.message : 'Unable to update scheduled transfer.';
                showFeedback(feedbackEl, 'danger', msg);
            } finally {
                setFormBusy(targetForm, false);
            }
        });
    }

    if (typeof document !== 'undefined') {
        if (document.readyState === 'loading') {
            document.addEventListener('DOMContentLoaded', initScheduledTransfersIntegration);
        } else {
            initScheduledTransfersIntegration();
        }
    }

    if (typeof module !== 'undefined' && module.exports) {
        module.exports = { initScheduledTransfersIntegration };
    }
}(typeof window !== 'undefined' ? window : globalThis));
