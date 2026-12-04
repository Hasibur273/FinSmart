/**
 * FinSmart - Customer Dashboard Read-Only REST API Integration (Phase 5.4 - Module 1)
 *
 * Progressively connects customer/dashboard.php (#dashboardSectionRoot) to GET /api/v1/dashboard.php
 * via window.FinSmartAPI.dashboard.get() while preserving PHP rendering and Chart.js fallback.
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

    function formatDateTimeMDYHi(dtStr) {
        if (!dtStr) return '';
        const dt = new Date(String(dtStr).replace(' ', 'T'));
        if (Number.isNaN(dt.getTime())) return String(dtStr);
        const months = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
        const hh = String(dt.getHours()).padStart(2, '0');
        const mm = String(dt.getMinutes()).padStart(2, '0');
        return `${months[dt.getMonth()]} ${String(dt.getDate()).padStart(2, '0')}, ${dt.getFullYear()} ${hh}:${mm}`;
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
            active: 'bg-success-subtle text-success border border-success-subtle',
            completed: 'bg-success-subtle text-success border border-success-subtle',
            pending: 'bg-warning-subtle text-warning-emphasis border border-warning-subtle',
            frozen: 'bg-danger-subtle text-danger border border-danger-subtle',
            failed: 'bg-danger-subtle text-danger border border-danger-subtle',
            closed: 'bg-dark-subtle text-dark border border-dark-subtle',
            reversed: 'bg-secondary-subtle text-secondary border border-secondary-subtle',
        };
        const key = String(status || 'pending');
        const cls = map[key] || 'bg-secondary-subtle text-secondary';
        const span = document.createElement('span');
        span.className = `badge rounded-pill px-2 py-1 fw-medium ${cls}`;
        span.textContent = key.charAt(0).toUpperCase() + key.slice(1).replace(/_/g, ' ');
        return span;
    }

    function buildFraudBadge(risk, labelText) {
        const map = {
            normal: 'bg-success-subtle text-success border border-success-subtle',
            low: 'bg-success-subtle text-success border border-success-subtle',
            medium: 'bg-warning-subtle text-warning-emphasis border border-warning-subtle',
            high: 'bg-danger-subtle text-danger border border-danger-subtle',
        };
        const key = String(risk || 'normal');
        const cls = map[key] || 'bg-secondary-subtle text-secondary';
        const span = document.createElement('span');
        span.className = `badge rounded-pill px-2 py-1 fw-medium ${cls}`;
        span.textContent = labelText || key.charAt(0).toUpperCase() + key.slice(1);
        return span;
    }

    function initDashboardIntegration() {
        const API = global.FinSmartAPI;
        const root = document.getElementById('dashboardSectionRoot');
        if (!API || !API.dashboard || !root || typeof document === 'undefined') {
            return;
        }

        const baseMeta = document.querySelector('meta[name="base-url"]');
        const baseUrl = (baseMeta ? baseMeta.getAttribute('content') || '' : '').replace(/\/+$/, '');

        let currentExpenseMonth = root.dataset.expenseMonth || '';

        const feedbackEl = document.getElementById('dashboardApiFeedback');
        const lowBalanceWrapper = document.getElementById('dashboardLowBalanceWrapper');
        const budgetGuardWrapper = document.getElementById('dashboardBudgetGuardWrapper');

        const totalBalEl = document.getElementById('dashTotalBalance');
        const accountsMetaEl = document.getElementById('dashAccountsMeta');
        const inflowEl = document.getElementById('dashMonthlyInflow');
        const outflowEl = document.getElementById('dashMonthlyOutflow');
        const activeSchedEl = document.getElementById('dashActiveScheduledCount');

        const expSubtitleEl = document.getElementById('dashExpenseMonthSubtitle');
        const expMonthForm = document.getElementById('dashboardExpenseMonthForm');
        const expMonthInput = document.getElementById('dashboardExpenseMonthInput');
        const expTotalEl = document.getElementById('dashExpenseTotalAmount');
        const expTxnCountEl = document.getElementById('dashExpenseTxnCount');
        const expTopCatEl = document.getElementById('dashExpenseTopCategory');
        const expBodyWrapper = document.getElementById('dashExpenseBodyWrapper');

        const accountsGrid = document.getElementById('dashboardAccountsGrid');
        const goalsWrapper = document.getElementById('dashboardGoalsWrapper');
        const recentTxnsTbody = document.getElementById('dashboardRecentTxnsTbody');

        function renderLowBalanceBanner(balances) {
            if (!lowBalanceWrapper || !balances) return;
            const list = Array.isArray(balances.low_balance_accounts) ? balances.low_balance_accounts : [];
            const threshold = Number(balances.low_balance_threshold || 500);

            lowBalanceWrapper.textContent = '';
            if (list.length === 0) return;

            const banner = document.createElement('div');
            banner.className = 'alert alert-danger border border-danger border-start border-4 shadow-sm rounded-4 p-4 mb-4';
            banner.setAttribute('role', 'alert');
            banner.id = 'lowBalanceAlertBanner';

            const outer = document.createElement('div');
            outer.className = 'd-flex flex-wrap align-items-start justify-content-between gap-3';

            const left = document.createElement('div');
            left.className = 'd-flex align-items-start gap-3';

            const iconSpan = document.createElement('span');
            iconSpan.className = 'kpi-icon bg-danger text-white mt-1';
            const ic = document.createElement('i');
            ic.className = 'bi bi-exclamation-triangle-fill';
            iconSpan.appendChild(ic);

            const content = document.createElement('div');
            const h6 = document.createElement('h6');
            h6.className = 'fw-bold text-danger mb-1';
            h6.textContent = 'Warning: Your account balance is below 500 BDT.';

            const sub = document.createElement('div');
            sub.className = 'small text-dark mb-2';
            sub.textContent = `Please deposit funds to maintain your minimum recommended balance of ${formatBdt(threshold)}.`;

            const badges = document.createElement('div');
            badges.className = 'd-flex flex-wrap gap-2';
            list.forEach((acc) => {
                const badge = document.createElement('span');
                badge.className = 'badge bg-white text-danger border border-danger-subtle px-3 py-2';
                const accType = String(acc.account_type || '');
                badge.appendChild(document.createTextNode(`${accType.charAt(0).toUpperCase() + accType.slice(1)} (`));
                const numSpan = document.createElement('span');
                numSpan.className = 'font-mono';
                numSpan.textContent = String(acc.account_number || '');
                badge.appendChild(numSpan);
                badge.appendChild(document.createTextNode(') — Available Balance: '));
                const strong = document.createElement('strong');
                strong.textContent = String(acc.formatted_balance || formatBdt(acc.balance));
                badge.appendChild(strong);
                badges.appendChild(badge);
            });

            content.appendChild(h6);
            content.appendChild(sub);
            content.appendChild(badges);
            left.appendChild(iconSpan);
            left.appendChild(content);

            const cta = document.createElement('a');
            cta.href = `${baseUrl}/customer/deposit_withdraw.php`;
            cta.className = 'btn btn-danger btn-sm rounded-pill px-3 fw-semibold align-self-center';
            const ctaIc = document.createElement('i');
            ctaIc.className = 'bi bi-plus-circle me-1';
            cta.appendChild(ctaIc);
            cta.appendChild(document.createTextNode(' Deposit Now'));

            outer.appendChild(left);
            outer.appendChild(cta);
            banner.appendChild(outer);
            lowBalanceWrapper.appendChild(banner);
        }

        function syncCashflowChart(trend) {
            if (!Array.isArray(trend) || !global.Chart) return;
            const canvas = document.getElementById('customerCashflowChart');
            const chart = canvas ? global.Chart.getChart(canvas) : null;
            if (!chart) return;
            chart.data.labels = trend.map((m) => String(m.label || ''));
            chart.data.datasets[0].data = trend.map((m) => Number(m.income || 0));
            chart.data.datasets[1].data = trend.map((m) => Number(m.expense || 0));
            chart.update();
        }

        function syncExpenseBreakdown(breakdown) {
            if (!breakdown || typeof breakdown !== 'object') return;
            const monthLabel = String(breakdown.month_label || breakdown.month || '');
            const totalExp = Number(breakdown.total_expense || 0);
            const cats = Array.isArray(breakdown.categories) ? breakdown.categories : [];
            const totalTxns = cats.reduce((acc, c) => acc + Number(c.txn_count || 0), 0);

            currentExpenseMonth = String(breakdown.month || currentExpenseMonth);
            root.dataset.expenseMonth = currentExpenseMonth;
            if (expMonthInput && expMonthInput.value !== currentExpenseMonth) {
                expMonthInput.value = currentExpenseMonth;
            }

            if (expSubtitleEl) expSubtitleEl.textContent = `${monthLabel} • Outgoing expenses only`;
            if (expTotalEl) expTotalEl.textContent = formatBdt(totalExp);
            if (expTxnCountEl) expTxnCountEl.textContent = String(totalTxns);
            if (expTopCatEl) expTopCatEl.textContent = breakdown.top_category ? String(breakdown.top_category) : 'None';

            if (!expBodyWrapper) return;

            const existingCanvas = document.getElementById('customerCategoryChart');
            const existingChart = existingCanvas && global.Chart ? global.Chart.getChart(existingCanvas) : null;

            if (totalExp <= 0) {
                if (existingChart) existingChart.destroy();
                expBodyWrapper.textContent = '';
                const empty = document.createElement('div');
                empty.className = 'd-flex flex-column align-items-center justify-content-center text-muted py-5';
                const ic = document.createElement('i');
                ic.className = 'bi bi-pie-chart fs-1 mb-2 opacity-50';
                const p = document.createElement('p');
                p.className = 'small mb-0 text-center';
                p.appendChild(document.createTextNode(`No outgoing expenses recorded for ${monthLabel}.`));
                p.appendChild(document.createElement('br'));
                p.appendChild(document.createTextNode('Deposits and incoming transfers are excluded.'));
                empty.appendChild(ic);
                empty.appendChild(p);
                expBodyWrapper.appendChild(empty);
                return;
            }

            const catColors = ['#4f46e5', '#10b981', '#f59e0b', '#ef4444', '#06b6d4'];
            const labels = cats.map((c) => String(c.category || ''));
            const totals = cats.map((c) => Number(c.amount || 0));
            const percents = cats.map((c) => Number(c.percent || 0));

            let listEl = document.getElementById('monthlyExpenseSummaryList');
            if (!listEl || !existingCanvas) {
                expBodyWrapper.textContent = '';
                const row = document.createElement('div');
                row.className = 'row g-3 align-items-center';

                const chartCol = document.createElement('div');
                chartCol.className = 'col-sm-6';
                const chartBox = document.createElement('div');
                chartBox.style.height = '230px';
                chartBox.style.position = 'relative';
                const canvas = document.createElement('canvas');
                canvas.id = 'customerCategoryChart';
                chartBox.appendChild(canvas);
                chartCol.appendChild(chartBox);

                const listCol = document.createElement('div');
                listCol.className = 'col-sm-6';
                listEl = document.createElement('div');
                listEl.className = 'd-grid gap-2';
                listEl.id = 'monthlyExpenseSummaryList';
                listCol.appendChild(listEl);

                row.appendChild(chartCol);
                row.appendChild(listCol);
                expBodyWrapper.appendChild(row);

                if (global.Chart) {
                    new global.Chart(canvas, {
                        type: 'doughnut',
                        data: {
                            labels,
                            datasets: [{
                                data: totals,
                                backgroundColor: catColors,
                                borderWidth: 2,
                                borderColor: '#ffffff',
                            }],
                        },
                        options: {
                            responsive: true,
                            maintainAspectRatio: false,
                            cutout: '64%',
                            plugins: {
                                legend: {
                                    position: 'bottom',
                                    labels: { boxWidth: 10, font: { size: 11 } },
                                },
                                tooltip: {
                                    callbacks: {
                                        label: (ctx) => {
                                            const idx = ctx.dataIndex;
                                            const val = Number(ctx.raw || 0).toLocaleString('en-US', {
                                                minimumFractionDigits: 2,
                                                maximumFractionDigits: 2,
                                            });
                                            const pct = percents[idx] ?? 0;
                                            return ` ${ctx.label}: ৳${val} BDT (${pct}%)`;
                                        },
                                    },
                                },
                            },
                        },
                    });
                }
            } else if (existingChart) {
                existingChart.data.labels = labels;
                existingChart.data.datasets[0].data = totals;
                existingChart.options.plugins.tooltip.callbacks.label = (ctx) => {
                    const idx = ctx.dataIndex;
                    const val = Number(ctx.raw || 0).toLocaleString('en-US', {
                        minimumFractionDigits: 2,
                        maximumFractionDigits: 2,
                    });
                    const pct = percents[idx] ?? 0;
                    return ` ${ctx.label}: ৳${val} BDT (${pct}%)`;
                };
                existingChart.update();
            }

            listEl.textContent = '';
            cats.forEach((c, idx) => {
                const dotColor = catColors[idx % catColors.length];
                const item = document.createElement('div');
                item.className = 'd-flex justify-content-between align-items-center p-2 rounded-3 bg-light border small';

                const left = document.createElement('div');
                left.className = 'd-flex align-items-center gap-2';
                const dot = document.createElement('span');
                dot.className = 'rounded-circle d-inline-block';
                dot.style.width = '10px';
                dot.style.height = '10px';
                dot.style.backgroundColor = dotColor;

                const meta = document.createElement('div');
                const catName = document.createElement('div');
                catName.className = 'fw-semibold text-dark lh-1';
                catName.textContent = String(c.category || '');
                const cntDiv = document.createElement('div');
                cntDiv.className = 'text-muted';
                cntDiv.style.fontSize = '0.7rem';
                cntDiv.textContent = `${Number(c.txn_count || 0)} txn(s)`;
                meta.appendChild(catName);
                meta.appendChild(cntDiv);

                left.appendChild(dot);
                left.appendChild(meta);

                const right = document.createElement('div');
                right.className = 'text-end';
                const amtDiv = document.createElement('div');
                amtDiv.className = 'fw-bold text-dark';
                amtDiv.textContent = String(c.formatted_amount || formatBdt(c.amount));
                const pctDiv = document.createElement('div');
                pctDiv.className = 'text-primary fw-semibold';
                pctDiv.style.fontSize = '0.72rem';
                pctDiv.textContent = `${Number(c.percent || 0).toFixed(1)}%`;
                right.appendChild(amtDiv);
                right.appendChild(pctDiv);

                item.appendChild(left);
                item.appendChild(right);
                listEl.appendChild(item);
            });
        }

        function renderAccounts(accounts) {
            if (!accountsGrid || !Array.isArray(accounts)) return;
            accountsGrid.textContent = '';

            accounts.forEach((acc) => {
                const isLow = Boolean(acc.is_low_balance);
                const col = document.createElement('div');
                col.className = 'col-md-6';

                const card = document.createElement('div');
                card.className = `p-3 rounded-4 border ${isLow ? 'border-danger bg-danger-subtle bg-opacity-10' : 'bg-light'} h-100 d-flex flex-column justify-content-between`;

                const top = document.createElement('div');
                top.className = 'd-flex justify-content-between align-items-start mb-2';

                const left = document.createElement('div');
                const typeBadge = document.createElement('span');
                typeBadge.className = 'badge bg-primary-subtle text-primary text-uppercase';
                typeBadge.textContent = String(acc.account_type || '');
                left.appendChild(typeBadge);

                if (isLow) {
                    const lowBadge = document.createElement('span');
                    lowBadge.className = 'badge bg-danger text-white ms-1';
                    lowBadge.textContent = 'Low Balance';
                    left.appendChild(lowBadge);
                }

                const numRow = document.createElement('div');
                numRow.className = 'font-mono small text-muted mt-1 d-flex align-items-center gap-1';
                const numSpan = document.createElement('span');
                numSpan.textContent = String(acc.account_number || '');
                const copyBtn = document.createElement('button');
                copyBtn.type = 'button';
                copyBtn.className = 'btn btn-link btn-sm p-0 text-muted copy-btn';
                copyBtn.setAttribute('data-copy', String(acc.account_number || ''));
                copyBtn.title = 'Copy account number';
                copyBtn.dataset.dynamicCopy = '1';
                const copyIc = document.createElement('i');
                copyIc.className = 'bi bi-copy';
                copyBtn.appendChild(copyIc);
                numRow.appendChild(numSpan);
                numRow.appendChild(copyBtn);
                left.appendChild(numRow);

                top.appendChild(left);
                top.appendChild(buildStatusBadge(acc.status));

                const bottom = document.createElement('div');
                bottom.className = 'mt-2';
                const balDiv = document.createElement('div');
                balDiv.className = `h4 fw-bold ${isLow ? 'text-danger' : 'text-dark'} mb-0`;
                balDiv.textContent = String(acc.formatted_balance || formatBdt(acc.balance));

                const metaDiv = document.createElement('div');
                metaDiv.className = 'text-muted';
                metaDiv.style.fontSize = '0.75rem';
                metaDiv.textContent = `${acc.interest_rate}% APY • Limit ${formatBdt(acc.daily_transfer_limit)}/day`;
                bottom.appendChild(balDiv);
                bottom.appendChild(metaDiv);

                if (isLow) {
                    const warnDiv = document.createElement('div');
                    warnDiv.className = 'text-danger fw-semibold mt-1';
                    warnDiv.style.fontSize = '0.75rem';
                    const wIc = document.createElement('i');
                    wIc.className = 'bi bi-exclamation-circle me-1';
                    warnDiv.appendChild(wIc);
                    warnDiv.appendChild(document.createTextNode('Below 500 BDT minimum'));
                    bottom.appendChild(warnDiv);
                }

                card.appendChild(top);
                card.appendChild(bottom);
                col.appendChild(card);
                accountsGrid.appendChild(col);
            });
        }

        function renderGoals(goalsSummary) {
            if (!goalsWrapper || !goalsSummary) return;
            const list = Array.isArray(goalsSummary.recent_goals) ? goalsSummary.recent_goals : [];
            goalsWrapper.textContent = '';

            if (list.length === 0) {
                const empty = document.createElement('div');
                empty.className = 'text-center text-muted py-4 small';
                empty.appendChild(document.createTextNode('No savings goals yet. '));
                const link = document.createElement('a');
                link.href = `${baseUrl}/customer/goals.php`;
                link.textContent = 'Create your first goal';
                empty.appendChild(link);
                empty.appendChild(document.createTextNode('.'));
                goalsWrapper.appendChild(empty);
                return;
            }

            const stack = document.createElement('div');
            stack.className = 'd-grid gap-3';
            list.forEach((g) => {
                const target = Number(g.target_amount || 0);
                const saved = Number(g.current_amount || 0);
                const remain = Math.max(0, target - saved);
                const pct = Number(g.progress_percent || 0);
                const done = g.status === 'completed' || saved >= target;

                const box = document.createElement('div');
                box.className = `p-3 rounded-3 border ${done ? 'border-success bg-success-subtle bg-opacity-10' : 'bg-light'}`;

                const top = document.createElement('div');
                top.className = 'd-flex justify-content-between align-items-center mb-1';
                const title = document.createElement('span');
                title.className = 'fw-semibold small text-dark';
                title.textContent = String(g.goal_name || '');
                const pctSpan = document.createElement('span');
                pctSpan.className = `small fw-bold ${done ? 'text-success' : 'text-primary'}`;
                pctSpan.textContent = `${pct.toFixed(1)}% ${done ? '• Completed' : ''}`;
                top.appendChild(title);
                top.appendChild(pctSpan);

                const prog = document.createElement('div');
                prog.className = 'progress';
                prog.style.height = '8px';
                const bar = document.createElement('div');
                bar.className = `progress-bar ${done ? 'bg-success' : 'bg-primary'} rounded-pill`;
                bar.style.width = `${pct}%`;
                prog.appendChild(bar);

                const foot = document.createElement('div');
                foot.className = 'd-flex justify-content-between text-muted mt-1';
                foot.style.fontSize = '0.74rem';
                [
                    `Saved: ${formatBdt(saved)}`,
                    `Remaining: ${formatBdt(remain)}`,
                    `Target: ${formatBdt(target)}`,
                ].forEach((txt) => {
                    const sp = document.createElement('span');
                    sp.textContent = txt;
                    foot.appendChild(sp);
                });

                box.appendChild(top);
                box.appendChild(prog);
                box.appendChild(foot);
                stack.appendChild(box);
            });
            goalsWrapper.appendChild(stack);
        }

        function renderRecentTxns(txns) {
            if (!recentTxnsTbody || !Array.isArray(txns)) return;
            recentTxnsTbody.textContent = '';

            if (txns.length === 0) {
                const tr = document.createElement('tr');
                const td = document.createElement('td');
                td.colSpan = 7;
                td.className = 'text-center text-muted py-4';
                td.textContent = 'No transactions recorded yet.';
                tr.appendChild(td);
                recentTxnsTbody.appendChild(tr);
                return;
            }

            txns.forEach((t) => {
                const isCredit = t.direction === 'credit' || t.transaction_type === 'deposit' || t.transaction_type === 'received';
                const tr = document.createElement('tr');

                const tdRef = document.createElement('td');
                tdRef.className = 'font-mono fw-semibold text-dark';
                tdRef.textContent = String(t.reference_no || '');

                const tdDet = document.createElement('td');
                const typeDiv = document.createElement('div');
                typeDiv.className = 'fw-semibold text-dark';
                typeDiv.textContent = `${String(t.type_label || t.transaction_type || '')} (${String(t.account_number || '')})`;
                const descDiv = document.createElement('div');
                descDiv.className = 'text-muted';
                descDiv.style.fontSize = '0.78rem';
                descDiv.textContent = t.description ? String(t.description) : '—';
                tdDet.appendChild(typeDiv);
                tdDet.appendChild(descDiv);

                const tdCat = document.createElement('td');
                const catBadge = document.createElement('span');
                catBadge.className = 'badge bg-light text-dark border';
                catBadge.textContent = String(t.category || '');
                tdCat.appendChild(catBadge);

                const tdDate = document.createElement('td');
                tdDate.className = 'text-muted';
                tdDate.textContent = formatDateTimeMDYHi(t.created_at);

                const tdAmt = document.createElement('td');
                tdAmt.className = `text-end fw-bold ${isCredit ? 'text-success' : 'text-danger'}`;
                tdAmt.textContent = String(t.formatted_amount || `${isCredit ? '+' : '-'}${formatBdt(t.amount)}`);

                const tdFraud = document.createElement('td');
                tdFraud.appendChild(buildFraudBadge(t.fraud_risk_status, t.fraud_status_label));

                const tdStatus = document.createElement('td');
                tdStatus.appendChild(buildStatusBadge(t.status));

                tr.appendChild(tdRef);
                tr.appendChild(tdDet);
                tr.appendChild(tdCat);
                tr.appendChild(tdDate);
                tr.appendChild(tdAmt);
                tr.appendChild(tdFraud);
                tr.appendChild(tdStatus);
                recentTxnsTbody.appendChild(tr);
            });
        }

        function applyDashboardPayload(data) {
            if (!data || typeof data !== 'object') return;
            const balances = data.balances || {};
            const monthly = data.monthly_summary || {};
            const customer = data.customer || {};
            const approval = String(customer.approval_status || 'approved');

            renderLowBalanceBanner(balances);

            if (budgetGuardWrapper && data.budget_guard) {
                const totalAlerts = Number(data.budget_guard.warnings_count || 0) + Number(data.budget_guard.exceeded_count || 0);
                if (totalAlerts === 0) {
                    budgetGuardWrapper.textContent = '';
                }
            }

            if (totalBalEl && balances.formatted_total_balance) {
                totalBalEl.textContent = balances.formatted_total_balance;
            }
            if (accountsMetaEl && balances.accounts_count !== undefined) {
                accountsMetaEl.textContent = `${Number(balances.accounts_count)} Account(s) • ${approval.charAt(0).toUpperCase() + approval.slice(1)}`;
            }
            if (inflowEl && monthly.formatted_inflow) {
                inflowEl.textContent = monthly.formatted_inflow;
            }
            if (outflowEl && monthly.formatted_outflow) {
                outflowEl.textContent = monthly.formatted_outflow;
            }
            if (activeSchedEl && data.active_scheduled_transfers !== undefined) {
                activeSchedEl.textContent = String(Number(data.active_scheduled_transfers || 0));
            }

            syncCashflowChart(data.cashflow_trend);
            syncExpenseBreakdown(data.expense_breakdown);
            renderAccounts(data.accounts);
            renderGoals(data.savings_goals);
            renderRecentTxns(data.recent_transactions);
        }

        async function refreshDashboard(expenseMonth) {
            const params = expenseMonth ? { expense_month: expenseMonth } : undefined;
            const res = await API.dashboard.get(params);
            applyDashboardPayload(res || {});
        }

        if (accountsGrid) {
            accountsGrid.addEventListener('click', async (e) => {
                const btn = e.target.closest('button.copy-btn[data-dynamic-copy="1"]');
                if (!btn || !global.navigator || !global.navigator.clipboard) return;
                const text = btn.getAttribute('data-copy');
                if (!text) return;
                try {
                    await global.navigator.clipboard.writeText(text);
                    const icon = btn.querySelector('i');
                    if (icon) {
                        icon.className = 'bi bi-check2 text-success';
                        setTimeout(() => {
                            icon.className = 'bi bi-copy';
                        }, 1500);
                    }
                } catch (_) {
                    // Clipboard unavailable
                }
            });
        }

        if (expMonthInput) {
            expMonthInput.onchange = null;
            expMonthInput.addEventListener('change', async () => {
                const monthVal = (expMonthInput.value || '').trim();
                if (!/^\d{4}-(0[1-9]|1[0-2])$/.test(monthVal)) return;
                hideFeedback(feedbackEl);
                try {
                    await refreshDashboard(monthVal);
                    if (global.history && typeof global.history.replaceState === 'function') {
                        const url = new URL(global.location.href);
                        url.searchParams.set('expense_month', monthVal);
                        global.history.replaceState(null, '', url.pathname + url.search + '#smartExpenseSection');
                    }
                } catch (err) {
                    const msg = err && err.message ? err.message : 'Unable to refresh dashboard data.';
                    showFeedback(feedbackEl, 'danger', msg);
                }
            });
        }

        if (expMonthForm) {
            expMonthForm.addEventListener('submit', async (e) => {
                e.preventDefault();
                const monthVal = expMonthInput ? expMonthInput.value.trim() : '';
                if (!/^\d{4}-(0[1-9]|1[0-2])$/.test(monthVal)) return;
                hideFeedback(feedbackEl);
                try {
                    await refreshDashboard(monthVal);
                } catch (err) {
                    const msg = err && err.message ? err.message : 'Unable to refresh dashboard data.';
                    showFeedback(feedbackEl, 'danger', msg);
                }
            });
        }

        // Initial non-blocking read-only dashboard sync
        refreshDashboard(currentExpenseMonth).catch(() => {
            // Preserve server-rendered PHP state silently on transient background fetch issues
        });
    }

    if (typeof document !== 'undefined') {
        if (document.readyState === 'loading') {
            document.addEventListener('DOMContentLoaded', initDashboardIntegration);
        } else {
            initDashboardIntegration();
        }
    }

    if (typeof module !== 'undefined' && module.exports) {
        module.exports = { initDashboardIntegration };
    }
}(typeof window !== 'undefined' ? window : globalThis));
