/**
 * FinSmart - Monthly Budget Guard Frontend REST API Integration (Phase 5.3 - Module 2)
 *
 * Progressively connects customer/budgets.php and customer/analytics.php (#budget-guard)
 * to /api/v1/budgets.php via window.FinSmartAPI while keeping native PHP POST forms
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

    function initBudgetsIntegration() {
        const API = global.FinSmartAPI;
        const root = document.getElementById('budget-guard');
        if (!API || !API.budgets || !root || typeof document === 'undefined') {
            return;
        }

        let selectedMonth = root.dataset.selectedMonth || '';
        const formActionUrl = root.dataset.formAction || '';
        const isAnalyticsPage = Boolean(document.getElementById('analyticsExpenseDoughnut'));

        const feedbackEl = document.getElementById('budgetApiFeedback');
        const alertsContainer = document.getElementById('budgetGuardAlertsContainer');
        const totalBudgetEl = document.getElementById('budgetTotalAmount');
        const totalMonthLabelEl = document.getElementById('budgetTotalMonthLabel');
        const totalExpenseEl = document.getElementById('budgetTotalExpense');
        const totalRemainingEl = document.getElementById('budgetTotalRemaining');
        const alertCountEl = document.getElementById('budgetAlertTotalCount');
        const alertBreakdownEl = document.getElementById('budgetAlertBreakdown');
        const headingEl = document.getElementById('budgetGuardHeading');
        const rowsWrapper = document.getElementById('budgetRowsWrapper');

        const monthFilterForm = document.getElementById('budgetMonthFilterForm');
        const monthFilterInput = document.getElementById('budgetMonthFilterInput');

        const saveForm = document.getElementById('saveBudgetForm');
        const saveMonthInput = document.getElementById('budget_month_input');
        const saveCategorySelect = document.getElementById('budget_category_select');
        const saveLimitInput = document.getElementById('budget_limit_input');

        const editModalEl = document.getElementById('editBudgetModal');
        const editForm = document.getElementById('editBudgetForm');
        const editFeedbackEl = document.getElementById('editBudgetApiFeedback');
        const editIdInput = document.getElementById('editBudgetId');
        const editMonthInput = document.getElementById('editBudgetMonth');
        const editCatHiddenInput = document.getElementById('editBudgetCategoryHidden');
        const editLabelInput = document.getElementById('editBudgetLabel');
        const editLimitInput = document.getElementById('editBudgetLimit');

        const compareChartBody = document.getElementById('budgetCompareChartBody');

        function getFallbackCsrfToken() {
            const existing = root.querySelector('input[name="csrf_token"]');
            return existing ? existing.value : '';
        }

        function openEditModalFromButton(btn) {
            if (!editModalEl || !global.bootstrap) return;
            const cat = btn.getAttribute('data-category') || '';
            const mon = btn.getAttribute('data-month') || '';
            if (editIdInput) editIdInput.value = btn.getAttribute('data-budget-id') || '';
            if (editMonthInput) editMonthInput.value = mon;
            if (editCatHiddenInput) editCatHiddenInput.value = cat;
            if (editLabelInput) editLabelInput.value = `${cat} (${mon})`;
            if (editLimitInput) editLimitInput.value = btn.getAttribute('data-limit') || '';
            hideFeedback(editFeedbackEl);
            global.bootstrap.Modal.getOrCreateInstance(editModalEl).show();
        }

        function renderAlerts(guard) {
            if (!alertsContainer) return;
            alertsContainer.textContent = '';

            const monthLabel = String(guard.month_label || guard.month || '');
            const exceeded = Array.isArray(guard.exceeded) ? guard.exceeded : [];
            const warnings = Array.isArray(guard.warnings) ? guard.warnings : [];

            if (exceeded.length > 0) {
                const alertDiv = document.createElement('div');
                alertDiv.className = 'alert alert-danger border border-danger border-start border-4 shadow-sm rounded-4 p-4 mb-3';
                alertDiv.setAttribute('role', 'alert');
                alertDiv.id = 'budgetExceededAlert';

                const flex = document.createElement('div');
                flex.className = 'd-flex align-items-start gap-3';

                const iconSpan = document.createElement('span');
                iconSpan.className = 'kpi-icon bg-danger text-white mt-1';
                const icon = document.createElement('i');
                icon.className = 'bi bi-exclamation-octagon-fill';
                iconSpan.appendChild(icon);

                const body = document.createElement('div');
                const h6 = document.createElement('h6');
                h6.className = 'fw-bold text-danger mb-1';
                h6.textContent = `Budget Exceeded Alert (100%+) — ${monthLabel}`;

                const desc = document.createElement('div');
                desc.className = 'small text-dark mb-2';
                desc.textContent = 'You have reached or exceeded your monthly budget limit in the following category(ies):';

                const badgesWrap = document.createElement('div');
                badgesWrap.className = 'd-flex flex-wrap gap-2';

                exceeded.forEach((ex) => {
                    const badge = document.createElement('span');
                    badge.className = 'badge bg-white text-danger border border-danger-subtle px-3 py-2';
                    const strong = document.createElement('strong');
                    strong.textContent = String(ex.category || '');
                    badge.appendChild(strong);
                    const pct = Number(ex.used_pct || 0).toFixed(1);
                    badge.appendChild(
                        document.createTextNode(`: ${formatBdt(ex.spent)} / ${formatBdt(ex.budget_limit)} (${pct}% used)`)
                    );
                    badgesWrap.appendChild(badge);
                });

                body.appendChild(h6);
                body.appendChild(desc);
                body.appendChild(badgesWrap);
                flex.appendChild(iconSpan);
                flex.appendChild(body);
                alertDiv.appendChild(flex);
                alertsContainer.appendChild(alertDiv);
            }

            if (warnings.length > 0) {
                const alertDiv = document.createElement('div');
                alertDiv.className = 'alert alert-warning border border-warning border-start border-4 shadow-sm rounded-4 p-4 mb-3';
                alertDiv.setAttribute('role', 'alert');
                alertDiv.id = 'budgetWarningAlert';

                const flex = document.createElement('div');
                flex.className = 'd-flex align-items-start gap-3';

                const iconSpan = document.createElement('span');
                iconSpan.className = 'kpi-icon bg-warning text-dark mt-1';
                const icon = document.createElement('i');
                icon.className = 'bi bi-exclamation-triangle-fill';
                iconSpan.appendChild(icon);

                const body = document.createElement('div');
                const h6 = document.createElement('h6');
                h6.className = 'fw-bold text-warning-emphasis mb-1';
                h6.textContent = `Budget Warning (80%+ Used) — ${monthLabel}`;

                const desc = document.createElement('div');
                desc.className = 'small text-dark mb-2';
                desc.textContent = 'Spending has reached at least 80% of your monthly budget:';

                const badgesWrap = document.createElement('div');
                badgesWrap.className = 'd-flex flex-wrap gap-2';

                warnings.forEach((wn) => {
                    const badge = document.createElement('span');
                    badge.className = 'badge bg-white text-warning-emphasis border border-warning-subtle px-3 py-2';
                    const strong = document.createElement('strong');
                    strong.textContent = String(wn.category || '');
                    badge.appendChild(strong);
                    const pct = Number(wn.used_pct || 0).toFixed(1);
                    badge.appendChild(
                        document.createTextNode(
                            `: ${formatBdt(wn.spent)} / ${formatBdt(wn.budget_limit)} (${pct}% used • Remaining: ${formatBdt(wn.remaining)})`
                        )
                    );
                    badgesWrap.appendChild(badge);
                });

                body.appendChild(h6);
                body.appendChild(desc);
                body.appendChild(badgesWrap);
                flex.appendChild(iconSpan);
                flex.appendChild(body);
                alertDiv.appendChild(flex);
                alertsContainer.appendChild(alertDiv);
            }
        }

        function buildBudgetRow(row, currentMonth, csrfToken) {
            const state = String(row.guard_state || 'normal');
            let borderCls = 'bg-light';
            let barCls = 'bg-success';
            let badgeCls = 'badge bg-success-subtle text-success border border-success-subtle rounded-pill';
            let badgeText = 'On Track';

            if (state === 'exceeded') {
                borderCls = 'border-danger bg-danger-subtle bg-opacity-10';
                barCls = 'bg-danger';
                badgeCls = 'badge bg-danger text-white rounded-pill';
                badgeText = 'Exceeded (100%+)';
            } else if (state === 'warning') {
                borderCls = 'border-warning bg-warning-subtle bg-opacity-10';
                barCls = 'bg-warning text-dark';
                badgeCls = 'badge bg-warning text-dark rounded-pill';
                badgeText = 'Warning (80%+)';
            }

            const card = document.createElement('div');
            card.className = `p-3 rounded-4 border ${borderCls}`;
            card.dataset.budgetRowId = String(row.id);

            const topRow = document.createElement('div');
            topRow.className = 'd-flex flex-wrap justify-content-between align-items-center gap-2 mb-2';

            const left = document.createElement('div');
            left.className = 'd-flex align-items-center gap-2';

            const catStrong = document.createElement('strong');
            catStrong.className = 'text-dark';
            catStrong.textContent = String(row.category || '');

            const stateBadge = document.createElement('span');
            stateBadge.className = badgeCls;
            stateBadge.textContent = badgeText;

            const txnSpan = document.createElement('span');
            txnSpan.className = 'small text-muted';
            txnSpan.textContent = `(${Number(row.txn_count || 0)} txn)`;

            left.appendChild(catStrong);
            left.appendChild(stateBadge);
            left.appendChild(txnSpan);

            const right = document.createElement('div');
            right.className = 'd-flex align-items-center gap-3 small';

            const usedSpan = document.createElement('span');
            usedSpan.className = `fw-bold ${state === 'exceeded' ? 'text-danger' : 'text-dark'}`;
            usedSpan.textContent = `${Number(row.used_pct || 0).toFixed(1)}% used`;

            const editBtn = document.createElement('button');
            editBtn.type = 'button';
            editBtn.className = 'btn btn-link btn-sm p-0 text-primary text-decoration-none btn-edit-budget';
            editBtn.dataset.budgetId = String(row.id);
            editBtn.dataset.category = String(row.category || '');
            editBtn.dataset.month = String(row.budget_month || currentMonth);
            editBtn.dataset.limit = Number(row.budget_limit || 0).toFixed(2);
            editBtn.dataset.dynamicEdit = '1';
            const editIcon = document.createElement('i');
            editIcon.className = 'bi bi-pencil-square me-1';
            editBtn.appendChild(editIcon);
            editBtn.appendChild(document.createTextNode('Edit'));

            const delForm = document.createElement('form');
            delForm.method = 'POST';
            delForm.action = formActionUrl;
            delForm.className = 'm-0 budget-delete-form';
            delForm.dataset.budgetId = String(row.id);
            delForm.dataset.category = String(row.category || '');
            delForm.dataset.month = String(row.budget_month || currentMonth);

            if (csrfToken) {
                const csrfIn = document.createElement('input');
                csrfIn.type = 'hidden';
                csrfIn.name = 'csrf_token';
                csrfIn.value = csrfToken;
                delForm.appendChild(csrfIn);
            }
            [
                ['action', 'delete_budget'],
                ['budget_id', String(row.id)],
                ['budget_month', String(row.budget_month || currentMonth)],
            ].forEach(([name, value]) => {
                const hidden = document.createElement('input');
                hidden.type = 'hidden';
                hidden.name = name;
                hidden.value = value;
                delForm.appendChild(hidden);
            });

            const delBtn = document.createElement('button');
            delBtn.type = 'submit';
            delBtn.className = 'btn btn-link btn-sm p-0 text-danger text-decoration-none';
            delBtn.title = 'Delete budget';
            const delIcon = document.createElement('i');
            delIcon.className = 'bi bi-trash';
            delBtn.appendChild(delIcon);
            delForm.appendChild(delBtn);

            right.appendChild(usedSpan);
            right.appendChild(editBtn);
            right.appendChild(delForm);

            topRow.appendChild(left);
            topRow.appendChild(right);

            const progressWrap = document.createElement('div');
            progressWrap.className = 'progress mb-2';
            progressWrap.style.height = '11px';

            const progressBar = document.createElement('div');
            progressBar.className = `progress-bar ${barCls} rounded-pill`;
            progressBar.setAttribute('role', 'progressbar');
            const barWidth = Number(row.bar_width || 0);
            progressBar.style.width = `${barWidth}%`;
            progressBar.setAttribute('aria-valuenow', String(barWidth));
            progressBar.setAttribute('aria-valuemin', '0');
            progressBar.setAttribute('aria-valuemax', '100');
            progressWrap.appendChild(progressBar);

            const bottomRow = document.createElement('div');
            bottomRow.className = 'd-flex flex-wrap justify-content-between small';

            const spentWrap = document.createElement('span');
            spentWrap.appendChild(document.createTextNode('Spent: '));
            const spentStrong = document.createElement('strong');
            spentStrong.textContent = formatBdt(row.spent);
            spentWrap.appendChild(spentStrong);
            spentWrap.appendChild(document.createTextNode(' of '));
            const limitStrong = document.createElement('strong');
            limitStrong.textContent = formatBdt(row.budget_limit);
            spentWrap.appendChild(limitStrong);

            const statusSpan = document.createElement('span');
            if (state === 'exceeded') {
                statusSpan.className = 'text-danger fw-bold';
                statusSpan.textContent = `Exceeded by ${formatBdt(row.over_by)} (Remaining: ${formatBdt(0)})`;
            } else {
                statusSpan.className = state === 'warning' ? 'text-warning-emphasis fw-bold' : 'text-success fw-semibold';
                statusSpan.textContent = `Remaining: ${formatBdt(row.remaining)}`;
            }

            bottomRow.appendChild(spentWrap);
            bottomRow.appendChild(statusSpan);

            card.appendChild(topRow);
            card.appendChild(progressWrap);
            card.appendChild(bottomRow);
            return card;
        }

        function syncAnalyticsCompareChart(budgets) {
            if (!compareChartBody || !global.Chart) {
                return;
            }
            const existingCanvas = document.getElementById('budgetCompareChart');
            const existingChart = existingCanvas ? global.Chart.getChart(existingCanvas) : null;

            if (!Array.isArray(budgets) || budgets.length === 0) {
                if (existingChart) {
                    existingChart.destroy();
                }
                compareChartBody.textContent = '';
                const emptyDiv = document.createElement('div');
                emptyDiv.className = 'text-center text-muted py-4 small';
                emptyDiv.textContent = 'Add monthly category budgets below to see your live spending vs. budget chart.';
                compareChartBody.appendChild(emptyDiv);
                return;
            }

            const labels = budgets.map((b) => String(b.category || ''));
            const limits = budgets.map((b) => Number(b.budget_limit || 0));
            const spent = budgets.map((b) => Number(b.spent || 0));

            if (existingChart) {
                existingChart.data.labels = labels;
                existingChart.data.datasets[0].data = limits;
                existingChart.data.datasets[1].data = spent;
                existingChart.update();
                return;
            }

            compareChartBody.textContent = '';
            const container = document.createElement('div');
            container.style.height = '290px';
            const canvas = document.createElement('canvas');
            canvas.id = 'budgetCompareChart';
            container.appendChild(canvas);
            compareChartBody.appendChild(container);

            new global.Chart(canvas, {
                type: 'bar',
                data: {
                    labels,
                    datasets: [
                        {
                            label: 'Monthly Budget (BDT)',
                            data: limits,
                            backgroundColor: 'rgba(148, 163, 184, 0.5)',
                            borderRadius: 6,
                        },
                        {
                            label: 'Actual Spent (BDT)',
                            data: spent,
                            backgroundColor: 'rgba(79, 70, 229, 0.85)',
                            borderRadius: 6,
                        },
                    ],
                },
                options: {
                    responsive: true,
                    maintainAspectRatio: false,
                    scales: { y: { beginAtZero: true } },
                },
            });
        }

        function renderGuard(guard) {
            if (!guard || typeof guard !== 'object') return;
            const currentMonth = String(guard.month || selectedMonth);
            const monthLabel = String(guard.month_label || currentMonth);
            selectedMonth = currentMonth;
            root.dataset.selectedMonth = currentMonth;

            const rows = Array.isArray(guard.budgets) ? guard.budgets : [];
            const warnings = Array.isArray(guard.warnings) ? guard.warnings : [];
            const exceeded = Array.isArray(guard.exceeded) ? guard.exceeded : [];

            renderAlerts(guard);

            if (totalBudgetEl) totalBudgetEl.textContent = formatBdt(guard.total_budget);
            if (totalMonthLabelEl) totalMonthLabelEl.textContent = monthLabel;
            if (totalExpenseEl) totalExpenseEl.textContent = formatBdt(guard.total_expense);
            if (totalRemainingEl) totalRemainingEl.textContent = formatBdt(guard.total_remaining);
            if (headingEl) headingEl.textContent = `Monthly Budget Guard — ${monthLabel}`;

            if (alertCountEl) {
                alertCountEl.textContent = String(warnings.length + exceeded.length);
                alertCountEl.classList.remove('text-danger', 'text-warning-emphasis', 'text-success');
                if (exceeded.length > 0) {
                    alertCountEl.classList.add('text-danger');
                } else if (warnings.length > 0) {
                    alertCountEl.classList.add('text-warning-emphasis');
                } else {
                    alertCountEl.classList.add('text-success');
                }
            }
            if (alertBreakdownEl) {
                alertBreakdownEl.textContent = `${exceeded.length} exceeded • ${warnings.length} warning`;
            }

            if (rowsWrapper) {
                const csrfToken = getFallbackCsrfToken();
                rowsWrapper.textContent = '';

                if (rows.length === 0) {
                    const emptyDiv = document.createElement('div');
                    emptyDiv.className = 'text-center text-muted py-5 small';
                    emptyDiv.id = 'budgetEmptyState';
                    const icon = document.createElement('i');
                    icon.className = 'bi bi-sliders fs-1 opacity-50 d-block mb-2';
                    emptyDiv.appendChild(icon);
                    emptyDiv.appendChild(
                        document.createTextNode(
                            `No monthly budgets configured for ${monthLabel} yet. Use the form on the right to set category limits.`
                        )
                    );
                    rowsWrapper.appendChild(emptyDiv);
                } else {
                    const grid = document.createElement('div');
                    grid.className = 'd-grid gap-3';
                    grid.id = 'budgetRowsGrid';
                    rows.forEach((row) => {
                        grid.appendChild(buildBudgetRow(row, currentMonth, csrfToken));
                    });
                    rowsWrapper.appendChild(grid);
                }
            }

            syncAnalyticsCompareChart(rows);
        }

        async function refreshGuard(monthToLoad) {
            const targetMonth = monthToLoad || selectedMonth;
            const res = await API.budgets.list(targetMonth ? { month: targetMonth } : undefined);
            renderGuard(res || {});
        }

        function syncMonthUrlAndInputs(monthVal) {
            if (monthFilterInput) {
                monthFilterInput.value = monthVal;
            }
            if (saveMonthInput) {
                saveMonthInput.value = monthVal;
            }
            if (global.history && typeof global.history.replaceState === 'function') {
                const url = new URL(global.location.href);
                url.searchParams.set('month', monthVal);
                global.history.replaceState(null, '', url.pathname + url.search + '#budget-guard');
            }
        }

        if (monthFilterInput && !isAnalyticsPage) {
            monthFilterInput.onchange = null;
            monthFilterInput.addEventListener('change', async () => {
                const newMonth = (monthFilterInput.value || '').trim();
                if (!/^\d{4}-(0[1-9]|1[0-2])$/.test(newMonth)) return;
                hideFeedback(feedbackEl);
                try {
                    await refreshGuard(newMonth);
                    syncMonthUrlAndInputs(newMonth);
                } catch (err) {
                    const msg = err && err.message ? err.message : 'Could not load budgets for the selected month.';
                    showFeedback(feedbackEl, 'danger', msg);
                }
            });
        }

        if (monthFilterForm && !isAnalyticsPage) {
            monthFilterForm.addEventListener('submit', async (e) => {
                e.preventDefault();
                const newMonth = monthFilterInput ? monthFilterInput.value.trim() : '';
                if (!/^\d{4}-(0[1-9]|1[0-2])$/.test(newMonth)) return;
                hideFeedback(feedbackEl);
                try {
                    await refreshGuard(newMonth);
                    syncMonthUrlAndInputs(newMonth);
                } catch (err) {
                    const msg = err && err.message ? err.message : 'Could not load budgets for the selected month.';
                    showFeedback(feedbackEl, 'danger', msg);
                }
            });
        }

        if (editModalEl) {
            editModalEl.addEventListener('show.bs.modal', () => {
                hideFeedback(editFeedbackEl);
            });
        }

        root.addEventListener('click', (e) => {
            const btn = e.target.closest('.btn-edit-budget');
            if (!btn || btn.dataset.dynamicEdit !== '1') return;
            openEditModalFromButton(btn);
        });

        if (saveForm) {
            saveForm.addEventListener('submit', async (e) => {
                if (e.defaultPrevented) return;
                e.preventDefault();
                if (saveForm.dataset.submitting === '1') return;

                hideFeedback(feedbackEl);

                const budgetMonth = (saveMonthInput ? saveMonthInput.value : selectedMonth).trim();
                const category = (saveCategorySelect ? saveCategorySelect.value : '').trim();
                const limitRaw = saveLimitInput ? saveLimitInput.value : '';
                const limit = Number(limitRaw);

                setFormBusy(saveForm, true, 'Saving...');
                try {
                    const res = await API.budgets.create({
                        category,
                        budget_month: budgetMonth,
                        budget_limit: limit,
                    });
                    const saved = res ? res.budget : null;
                    const savedLimit = saved && saved.budget_limit !== undefined ? saved.budget_limit : limit;

                    if (saveLimitInput) {
                        saveLimitInput.value = '';
                    }

                    if (!isAnalyticsPage && budgetMonth !== selectedMonth) {
                        await refreshGuard(budgetMonth);
                        syncMonthUrlAndInputs(budgetMonth);
                    } else if (budgetMonth === selectedMonth) {
                        await refreshGuard(selectedMonth);
                    }

                    showFeedback(
                        feedbackEl,
                        'success',
                        `Monthly budget for ${category} (${budgetMonth}) saved as ${formatBdt(savedLimit)}.`
                    );
                } catch (err) {
                    const msg = err && err.message ? err.message : 'Could not save monthly budget.';
                    showFeedback(feedbackEl, 'danger', msg);
                } finally {
                    setFormBusy(saveForm, false);
                }
            });
        }

        if (editForm) {
            editForm.addEventListener('submit', async (e) => {
                if (e.defaultPrevented) return;
                e.preventDefault();
                if (editForm.dataset.submitting === '1') return;

                hideFeedback(editFeedbackEl);
                hideFeedback(feedbackEl);

                const budgetId = Number(editIdInput ? editIdInput.value : 0);
                const cat = (editCatHiddenInput ? editCatHiddenInput.value : '').trim();
                const mon = (editMonthInput ? editMonthInput.value : '').trim();
                const limit = Number(editLimitInput ? editLimitInput.value : 0);

                if (!Number.isInteger(budgetId) || budgetId <= 0) {
                    showFeedback(editFeedbackEl || feedbackEl, 'danger', 'Invalid budget identifier.');
                    return;
                }

                setFormBusy(editForm, true, 'Updating...');
                try {
                    const res = await API.budgets.update(budgetId, { budget_limit: limit });
                    const updated = res ? res.budget : null;
                    const newLimit = updated && updated.budget_limit !== undefined ? updated.budget_limit : limit;

                    if (editModalEl && global.bootstrap) {
                        const instance = global.bootstrap.Modal.getInstance(editModalEl);
                        if (instance) instance.hide();
                    }

                    await refreshGuard(selectedMonth);
                    showFeedback(
                        feedbackEl,
                        'success',
                        `Updated ${cat} budget (${mon}) to ${formatBdt(newLimit)}.`
                    );
                } catch (err) {
                    const msg = err && err.message ? err.message : 'Could not update monthly budget.';
                    showFeedback(editFeedbackEl || feedbackEl, 'danger', msg);
                } finally {
                    setFormBusy(editForm, false);
                }
            });
        }

        root.addEventListener('submit', async (e) => {
            const form = e.target.closest('form.budget-delete-form');
            if (!form) return;
            if (e.defaultPrevented) return;
            e.preventDefault();
            if (form.dataset.submitting === '1') return;

            hideFeedback(feedbackEl);

            const idInput = form.querySelector('input[name="budget_id"]');
            const budgetId = Number(form.dataset.budgetId || (idInput ? idInput.value : 0));
            if (!Number.isInteger(budgetId) || budgetId <= 0) {
                showFeedback(feedbackEl, 'danger', 'Invalid budget identifier.');
                return;
            }

            setFormBusy(form, true);
            try {
                await API.budgets.remove(budgetId);
                await refreshGuard(selectedMonth);
                showFeedback(feedbackEl, 'info', 'Monthly budget rule removed.');
            } catch (err) {
                const msg = err && err.message ? err.message : 'Could not remove monthly budget rule.';
                showFeedback(feedbackEl, 'danger', msg);
            } finally {
                setFormBusy(form, false);
            }
        });
    }

    if (typeof document !== 'undefined') {
        if (document.readyState === 'loading') {
            document.addEventListener('DOMContentLoaded', initBudgetsIntegration);
        } else {
            initBudgetsIntegration();
        }
    }

    if (typeof module !== 'undefined' && module.exports) {
        module.exports = { initBudgetsIntegration };
    }
}(typeof window !== 'undefined' ? window : globalThis));
