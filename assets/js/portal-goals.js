/**
 * FinSmart - Savings Goals Frontend REST API Integration (Phase 5.3 - Module 1)
 *
 * Progressively connects customer/goals.php and customer/analytics.php (#goalsSectionRoot)
 * to /api/v1/goals.php via window.FinSmartAPI while keeping native PHP POST forms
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

    function formatGoalDueDate(ymd) {
        if (!ymd) return '';
        const dt = new Date(`${ymd}T00:00:00`);
        if (Number.isNaN(dt.getTime())) return String(ymd);
        const months = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
        return `${months[dt.getMonth()]} ${String(dt.getDate()).padStart(2, '0')}, ${dt.getFullYear()}`;
    }

    function showFeedback(el, type, message) {
        if (!el) return;
        el.className = `alert alert-${type} border-0 small py-2 mb-3`;
        el.textContent = String(message || '');
    }

    function setFormBusy(form, busy, busyLabel) {
        if (!form) return;
        form.dataset.submitting = busy ? '1' : '0';
        form.querySelectorAll('button[type="submit"], input[type="submit"]').forEach((btn) => {
            if (busy) {
                if (!btn.dataset.originalText) {
                    btn.dataset.originalText = btn.textContent || '';
                }
                btn.disabled = true;
                if (busyLabel) {
                    btn.textContent = busyLabel;
                }
            } else {
                btn.disabled = false;
                if (btn.dataset.originalText) {
                    btn.textContent = btn.dataset.originalText;
                }
            }
        });
    }

    function buildStatusBadge(status) {
        const map = {
            active: 'bg-success-subtle text-success border border-success-subtle',
            completed: 'bg-success-subtle text-success border border-success-subtle',
            paused: 'bg-secondary-subtle text-secondary border border-secondary-subtle',
            cancelled: 'bg-secondary-subtle text-secondary border border-secondary-subtle',
        };
        const span = document.createElement('span');
        span.className = `badge rounded-pill px-2 py-1 fw-medium ${map[status] || 'bg-secondary-subtle text-secondary'}`;
        span.textContent = status.charAt(0).toUpperCase() + status.slice(1).replace(/_/g, ' ');
        return span;
    }

    function initGoalsIntegration() {
        const API = global.FinSmartAPI;
        const root = document.getElementById('goalsSectionRoot');
        if (!API || !root || typeof document === 'undefined') {
            return;
        }

        const feedbackEl = document.getElementById('goalsApiFeedback');
        const totalEl = document.getElementById('goalsTotalCount');
        const activeEl = document.getElementById('goalsActiveCount');
        const completedEl = document.getElementById('goalsCompletedCount');
        const totalSavedEl = document.getElementById('goalsTotalSaved');
        const countPillEl = document.getElementById('goalsCountPill');
        const cardsWrapper = document.getElementById('goalsCardsWrapper');
        const completedWrapper = document.getElementById('completedGoalsWrapper');
        const createForm = document.getElementById('createGoalForm');
        const editModalEl = document.getElementById('editGoalModal');
        const editForm = document.getElementById('editGoalForm');
        const formActionUrl = root.dataset.formAction || '';

        function getFallbackCsrfInput() {
            const existing = root.querySelector('input[name="csrf_token"]');
            return existing ? existing.value : '';
        }

        function openEditModalFromButton(btn) {
            if (!editModalEl || !global.bootstrap) return;
            const idInput = document.getElementById('editGoalId');
            const nameInput = document.getElementById('editGoalName');
            const accInput = document.getElementById('editGoalAccountId');
            const targetInput = document.getElementById('editGoalTargetAmount');
            const dateInput = document.getElementById('editGoalTargetDate');
            if (idInput) idInput.value = btn.getAttribute('data-goal-id') || '';
            if (nameInput) nameInput.value = btn.getAttribute('data-goal-name') || '';
            if (accInput) accInput.value = btn.getAttribute('data-account-id') || '';
            if (targetInput) targetInput.value = btn.getAttribute('data-target-amount') || '';
            if (dateInput) dateInput.value = btn.getAttribute('data-target-date') || '';
            global.bootstrap.Modal.getOrCreateInstance(editModalEl).show();
        }

        function buildGoalCard(g) {
            const targetAmt = Number(g.target_amount) || 0;
            const savedAmt = Number(g.current_amount) || 0;
            const remainingAmt = Math.max(0, Number(g.remaining_amount) || 0);
            const pct = Number(g.progress_percent) || 0;
            const isCompleted = g.status === 'completed' || savedAmt >= targetAmt;

            const col = document.createElement('div');
            col.className = 'col-md-6';
            col.dataset.goalCardId = String(g.id);

            const card = document.createElement('div');
            card.className = `p-3 rounded-4 border ${isCompleted ? 'border-success bg-success-subtle bg-opacity-10' : 'bg-light'} h-100 d-flex flex-column justify-content-between`;

            const top = document.createElement('div');
            const header = document.createElement('div');
            header.className = 'd-flex justify-content-between align-items-start gap-2 mb-2';

            const titleWrap = document.createElement('div');
            const title = document.createElement('h6');
            title.className = 'fw-bold text-dark mb-0';
            title.textContent = g.goal_name || '';

            const sub = document.createElement('div');
            sub.className = 'text-muted';
            sub.style.fontSize = '0.75rem';
            sub.appendChild(document.createTextNode('Account: '));
            const accSpan = document.createElement('span');
            accSpan.className = 'font-mono';
            accSpan.textContent = g.account_number || '';
            sub.appendChild(accSpan);
            if (g.target_date) {
                sub.appendChild(document.createTextNode(` • Due ${formatGoalDueDate(g.target_date)}`));
            }

            titleWrap.append(title, sub);
            header.append(titleWrap, buildStatusBadge(isCompleted ? 'completed' : g.status));

            const progRow = document.createElement('div');
            progRow.className = 'd-flex justify-content-between align-items-center small mt-2 mb-1';
            const progLabel = document.createElement('span');
            progLabel.className = 'text-muted';
            progLabel.textContent = 'Progress';
            const progVal = document.createElement('span');
            progVal.className = `fw-bold ${isCompleted ? 'text-success' : 'text-primary'}`;
            progVal.textContent = `${pct.toFixed(1)}%`;
            progRow.append(progLabel, progVal);

            const progWrap = document.createElement('div');
            progWrap.className = 'progress mb-3';
            progWrap.style.height = '10px';
            const progBar = document.createElement('div');
            progBar.className = `progress-bar ${isCompleted ? 'bg-success' : 'bg-primary'} rounded-pill`;
            progBar.setAttribute('role', 'progressbar');
            progBar.style.width = `${pct}%`;
            progBar.setAttribute('aria-valuenow', String(pct));
            progBar.setAttribute('aria-valuemin', '0');
            progBar.setAttribute('aria-valuemax', '100');
            progWrap.appendChild(progBar);

            const statsRow = document.createElement('div');
            statsRow.className = 'row g-2 small text-center bg-white rounded-3 border p-2 mb-3';

            const mkStat = (cls, label, valText, valCls) => {
                const c = document.createElement('div');
                c.className = cls;
                const l = document.createElement('div');
                l.className = 'text-muted';
                l.style.fontSize = '0.7rem';
                l.textContent = label;
                const v = document.createElement('div');
                v.className = valCls;
                v.textContent = valText;
                c.append(l, v);
                return c;
            };

            statsRow.append(
                mkStat('col-4', 'Target', formatBdt(targetAmt), 'fw-bold text-dark'),
                mkStat('col-4 border-start', 'Saved', formatBdt(savedAmt), 'fw-bold text-success'),
                mkStat('col-4 border-start', 'Remaining', formatBdt(remainingAmt), `fw-bold ${remainingAmt <= 0 ? 'text-success' : 'text-danger'}`)
            );

            top.append(header, progRow, progWrap, statsRow);

            const bottom = document.createElement('div');
            const addForm = document.createElement('form');
            addForm.method = 'POST';
            addForm.action = formActionUrl;
            addForm.className = 'mb-2 goal-add-savings-form';

            const addCsrf = document.createElement('input');
            addCsrf.type = 'hidden';
            addCsrf.name = 'csrf_token';
            addCsrf.value = getFallbackCsrfInput();

            const addAct = document.createElement('input');
            addAct.type = 'hidden';
            addAct.name = 'action';
            addAct.value = 'add_savings';

            const addId = document.createElement('input');
            addId.type = 'hidden';
            addId.name = 'goal_id';
            addId.value = String(g.id);

            const grp = document.createElement('div');
            grp.className = 'input-group input-group-sm';
            const grpPre = document.createElement('span');
            grpPre.className = 'input-group-text bg-white';
            grpPre.textContent = 'BDT';
            const grpIn = document.createElement('input');
            grpIn.type = 'number';
            grpIn.name = 'amount';
            grpIn.className = 'form-control';
            grpIn.min = '0.01';
            grpIn.max = '100000000';
            grpIn.step = '0.01';
            grpIn.placeholder = 'Add savings';
            grpIn.required = true;
            const grpBtn = document.createElement('button');
            grpBtn.type = 'submit';
            grpBtn.className = `btn ${isCompleted ? 'btn-outline-success' : 'btn-success'} fw-semibold`;
            grpBtn.textContent = 'Add Savings';
            grp.append(grpPre, grpIn, grpBtn);
            addForm.append(addCsrf, addAct, addId, grp);

            const actionsRow = document.createElement('div');
            actionsRow.className = 'd-flex justify-content-between align-items-center pt-2 border-top';

            const editBtn = document.createElement('button');
            editBtn.type = 'button';
            editBtn.className = 'btn btn-link btn-sm text-primary p-0 text-decoration-none btn-edit-goal';
            editBtn.setAttribute('data-goal-id', String(g.id));
            editBtn.setAttribute('data-goal-name', g.goal_name || '');
            editBtn.setAttribute('data-account-id', String(g.account_id));
            editBtn.setAttribute('data-target-amount', targetAmt.toFixed(2));
            editBtn.setAttribute('data-target-date', g.target_date || '');
            editBtn.setAttribute('data-dynamic-edit', '1');
            const editIcon = document.createElement('i');
            editIcon.className = 'bi bi-pencil-square me-1';
            editBtn.append(editIcon, document.createTextNode('Edit Goal'));

            const delForm = document.createElement('form');
            delForm.method = 'POST';
            delForm.action = formActionUrl;
            delForm.className = 'm-0 needs-confirm goal-delete-form';
            delForm.setAttribute('data-confirm', `Delete savings goal '${g.goal_name || ''}'?`);
            delForm.dataset.dynamicGoalConfirm = '1';

            const delCsrf = document.createElement('input');
            delCsrf.type = 'hidden';
            delCsrf.name = 'csrf_token';
            delCsrf.value = getFallbackCsrfInput();
            const delAct = document.createElement('input');
            delAct.type = 'hidden';
            delAct.name = 'action';
            delAct.value = 'delete_goal';
            const delId = document.createElement('input');
            delId.type = 'hidden';
            delId.name = 'goal_id';
            delId.value = String(g.id);
            const delBtn = document.createElement('button');
            delBtn.type = 'submit';
            delBtn.className = 'btn btn-link btn-sm text-danger p-0 text-decoration-none';
            const delIcon = document.createElement('i');
            delIcon.className = 'bi bi-trash me-1';
            delBtn.append(delIcon, document.createTextNode('Delete'));
            delForm.append(delCsrf, delAct, delId, delBtn);

            actionsRow.append(editBtn, delForm);
            bottom.append(addForm, actionsRow);

            card.append(top, bottom);
            col.appendChild(card);
            return col;
        }

        function renderCompletedGoals(completedGoals) {
            if (!completedWrapper) return;
            if (!completedGoals || completedGoals.length === 0) {
                completedWrapper.replaceChildren();
                return;
            }

            const box = document.createElement('div');
            box.className = 'card border-success border-opacity-50 shadow-sm rounded-4 p-4';
            box.id = 'completedGoalsSection';

            const heading = document.createElement('h6');
            heading.className = 'fw-bold text-success mb-3';
            const icon = document.createElement('i');
            icon.className = 'bi bi-trophy-fill me-2';
            heading.append(icon, document.createTextNode(`Completed Savings Goals (${completedGoals.length})`));

            const resp = document.createElement('div');
            resp.className = 'table-responsive';
            const table = document.createElement('table');
            table.className = 'table table-sm align-middle mb-0 small';

            const thead = document.createElement('thead');
            thead.className = 'table-light text-muted text-uppercase';
            const headRow = document.createElement('tr');
            ['Goal', 'Target', 'Saved', 'Progress', 'Status'].forEach((colName) => {
                const th = document.createElement('th');
                th.textContent = colName;
                headRow.appendChild(th);
            });
            thead.appendChild(headRow);

            const tbody = document.createElement('tbody');
            completedGoals.forEach((cg) => {
                const tr = document.createElement('tr');
                const tdName = document.createElement('td');
                tdName.className = 'fw-semibold text-dark';
                tdName.textContent = cg.goal_name || '';

                const tdTarget = document.createElement('td');
                tdTarget.textContent = formatBdt(cg.target_amount);

                const tdSaved = document.createElement('td');
                tdSaved.className = 'text-success fw-bold';
                tdSaved.textContent = formatBdt(cg.current_amount);

                const tdPct = document.createElement('td');
                tdPct.textContent = '100.0%';

                const tdStat = document.createElement('td');
                tdStat.appendChild(buildStatusBadge('completed'));

                tr.append(tdName, tdTarget, tdSaved, tdPct, tdStat);
                tbody.appendChild(tr);
            });

            table.append(thead, tbody);
            resp.appendChild(table);
            box.append(heading, resp);
            completedWrapper.replaceChildren(box);
        }

        function renderGoalsState(data) {
            const goals = (data && data.goals) || [];
            const summary = (data && data.summary) || {};
            const completed = goals.filter((g) => g.status === 'completed' || Number(g.current_amount) >= Number(g.target_amount));

            if (totalEl) totalEl.textContent = String(summary.total_goals ?? goals.length);
            if (activeEl) activeEl.textContent = String(summary.active_goals ?? (goals.length - completed.length));
            if (completedEl) completedEl.textContent = String(summary.completed_goals ?? completed.length);
            if (totalSavedEl) totalSavedEl.textContent = formatBdt(summary.total_saved ?? 0);
            if (countPillEl) countPillEl.textContent = `${goals.length} goal(s)`;

            if (cardsWrapper) {
                if (goals.length === 0) {
                    const empty = document.createElement('div');
                    empty.className = 'text-center text-muted py-5 small';
                    empty.id = 'goalsEmptyState';
                    const icon = document.createElement('i');
                    icon.className = 'bi bi-piggy-bank fs-1 opacity-50 d-block mb-2';
                    empty.append(icon, document.createTextNode('No savings goals yet. Create your first goal using the form on the right.'));
                    cardsWrapper.replaceChildren(empty);
                } else {
                    const grid = document.createElement('div');
                    grid.className = 'row g-3';
                    grid.id = 'goalsCardsGrid';
                    goals.forEach((g) => grid.appendChild(buildGoalCard(g)));
                    cardsWrapper.replaceChildren(grid);
                }
            }

            renderCompletedGoals(completed);
        }

        async function refreshGoals() {
            const data = await API.goals.list();
            renderGoalsState(data);
        }

        // Delegate edit modal clicks for dynamically rendered cards
        if (cardsWrapper) {
            cardsWrapper.addEventListener('click', (e) => {
                const btn = e.target.closest('.btn-edit-goal[data-dynamic-edit="1"]');
                if (!btn) return;
                openEditModalFromButton(btn);
            });
        }

        // 1. Create Goal (POST /api/v1/goals.php)
        if (createForm) {
            createForm.addEventListener('submit', async (e) => {
                e.preventDefault();
                if (createForm.dataset.submitting === '1') return;

                const fd = new FormData(createForm);
                const payload = {
                    goal_name: String(fd.get('goal_name') || '').trim(),
                    account_id: Number(fd.get('account_id') || 0),
                    target_amount: Number(fd.get('target_amount') || 0),
                    target_date: String(fd.get('target_date') || '').trim() || null,
                };

                setFormBusy(createForm, true, 'Creating...');
                try {
                    const res = await API.goals.create(payload);
                    await refreshGoals();
                    createForm.reset();
                    const createdName = (res && res.goal && res.goal.goal_name) || payload.goal_name;
                    showFeedback(feedbackEl, 'success', `Savings goal '${createdName}' created with target ${formatBdt(payload.target_amount)}.`);
                } catch (err) {
                    showFeedback(feedbackEl, 'danger', err.message || 'Could not create savings goal.');
                } finally {
                    setFormBusy(createForm, false);
                }
            });
        }

        // 2. Edit Goal (PUT /api/v1/goals.php?id=...)
        if (editForm) {
            editForm.addEventListener('submit', async (e) => {
                e.preventDefault();
                if (editForm.dataset.submitting === '1') return;

                const fd = new FormData(editForm);
                const goalId = Number(fd.get('goal_id') || 0);
                const payload = {
                    goal_name: String(fd.get('goal_name') || '').trim(),
                    account_id: Number(fd.get('account_id') || 0),
                    target_amount: Number(fd.get('target_amount') || 0),
                    target_date: String(fd.get('target_date') || '').trim() || null,
                };

                setFormBusy(editForm, true, 'Saving...');
                try {
                    const res = await API.goals.update(goalId, payload);
                    await refreshGoals();
                    if (editModalEl && global.bootstrap) {
                        global.bootstrap.Modal.getInstance(editModalEl)?.hide();
                    }
                    const updatedName = (res && res.goal && res.goal.goal_name) || payload.goal_name;
                    showFeedback(feedbackEl, 'success', `Savings goal '${updatedName}' updated.`);
                } catch (err) {
                    showFeedback(feedbackEl, 'danger', err.message || 'Could not update savings goal.');
                } finally {
                    setFormBusy(editForm, false);
                }
            });
        }

        // 3. Add Savings & Delete Goal (delegated on #goalsCardsWrapper)
        if (cardsWrapper) {
            cardsWrapper.addEventListener('submit', async (e) => {
                const addForm = e.target.closest('.goal-add-savings-form');
                if (addForm) {
                    e.preventDefault();
                    if (addForm.dataset.submitting === '1') return;

                    const fd = new FormData(addForm);
                    const goalId = Number(fd.get('goal_id') || 0);
                    const amount = Number(fd.get('amount') || 0);

                    setFormBusy(addForm, true, 'Saving...');
                    try {
                        const res = await API.goals.addSavings(goalId, amount);
                        await refreshGoals();
                        const goal = res && res.goal ? res.goal : null;
                        const prefix = goal && goal.status === 'completed' ? 'Goal reached! ' : '';
                        showFeedback(feedbackEl, 'success', `${prefix}Added ${formatBdt(amount)} toward '${goal ? goal.goal_name : 'savings goal'}'.`);
                    } catch (err) {
                        showFeedback(feedbackEl, 'danger', err.message || 'Could not add savings.');
                    } finally {
                        setFormBusy(addForm, false);
                    }
                    return;
                }

                const delForm = e.target.closest('.goal-delete-form');
                if (delForm) {
                    if (e.defaultPrevented) {
                        return;
                    }
                    e.preventDefault();
                    if (delForm.dataset.dynamicGoalConfirm === '1') {
                        const msg = delForm.getAttribute('data-confirm') || 'Delete this savings goal?';
                        if (!global.confirm(msg)) {
                            return;
                        }
                    }
                    if (delForm.dataset.submitting === '1') return;

                    const fd = new FormData(delForm);
                    const goalId = Number(fd.get('goal_id') || 0);

                    setFormBusy(delForm, true, 'Deleting...');
                    try {
                        await API.goals.remove(goalId);
                        await refreshGoals();
                        showFeedback(feedbackEl, 'info', 'Savings goal deleted.');
                    } catch (err) {
                        showFeedback(feedbackEl, 'danger', err.message || 'Could not delete savings goal.');
                    } finally {
                        setFormBusy(delForm, false);
                    }
                }
            });
        }
    }

    if (typeof document !== 'undefined') {
        document.addEventListener('DOMContentLoaded', initGoalsIntegration);
    }
})(typeof window !== 'undefined' ? window : globalThis);
