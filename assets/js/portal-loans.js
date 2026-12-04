/**
 * FinSmart - Smart Loans Frontend REST API Integration (Phase 5.3 - Module 4)
 *
 * Progressively connects customer/loans.php (#loansSectionRoot, #loanApplyForm)
 * to /api/v1/loans.php via window.FinSmartAPI.loans while keeping PHP application
 * fallback and PHP loan_repayment (transactions/process.php) untouched.
 */

(function (global) {
    'use strict';

    function formatCurrency(amount) {
        const num = Number(amount) || 0;
        const prefix = num < 0 ? '-৳' : '৳';
        return prefix + Math.abs(num).toLocaleString('en-US', {
            minimumFractionDigits: 2,
            maximumFractionDigits: 2,
        });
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

    function buildStatusBadge(status) {
        const map = {
            approved: 'bg-success-subtle text-success border border-success-subtle',
            paid_off: 'bg-primary-subtle text-primary border border-primary-subtle',
            pending: 'bg-warning-subtle text-warning-emphasis border border-warning-subtle',
            rejected: 'bg-danger-subtle text-danger border border-danger-subtle',
            active: 'bg-success-subtle text-success border border-success-subtle',
        };
        const key = String(status || 'pending');
        const cls = map[key] || 'bg-secondary-subtle text-secondary';
        const label = key
            .split('_')
            .map((part) => (part ? part.charAt(0).toUpperCase() + part.slice(1) : ''))
            .join(' ');
        const span = document.createElement('span');
        span.className = `badge rounded-pill px-2 py-1 fw-medium ${cls}`;
        span.textContent = label;
        return span;
    }

    function initLoansIntegration() {
        const API = global.FinSmartAPI;
        const root = document.getElementById('loansSectionRoot');
        if (!API || !API.loans || !root || root.dataset.loansAvailable !== '1' || typeof document === 'undefined') {
            return;
        }

        const feedbackEl = document.getElementById('loansApiFeedback');
        const portfolioWrapper = document.getElementById('loansPortfolioWrapper');
        const applyForm = document.getElementById('loanApplyForm');
        const typeSelect = document.getElementById('loanTypeSelect');
        const accountSelect = document.getElementById('loanAccountId');
        const principalInput = document.getElementById('loanPrincipalInput');
        const termInput = document.getElementById('loanTermInput');
        const purposeInput = document.getElementById('loanPurposeInput');

        function buildLoanCard(l) {
            const card = document.createElement('div');
            card.className = 'p-4 rounded-4 border bg-light';
            card.dataset.loanId = String(l.id);
            card.dataset.loanStatus = String(l.status || 'pending');

            const headerRow = document.createElement('div');
            headerRow.className = 'd-flex flex-wrap justify-content-between align-items-start gap-2 mb-3';

            const leftInfo = document.createElement('div');
            const refSpan = document.createElement('span');
            refSpan.className = 'font-mono fw-bold text-primary';
            refSpan.textContent = String(l.loan_reference || '');

            const titleH6 = document.createElement('h6');
            titleH6.className = 'fw-bold mb-0 mt-1 text-capitalize';
            const loanTypeStr = String(l.loan_type || '');
            titleH6.textContent = `${loanTypeStr} Loan — ${String(l.purpose || '')}`;

            const accDiv = document.createElement('div');
            accDiv.className = 'small text-muted';
            accDiv.appendChild(document.createTextNode('Disbursement Account: '));
            const accSpan = document.createElement('span');
            accSpan.className = 'font-mono';
            accSpan.textContent = String(l.account_number || '');
            accDiv.appendChild(accSpan);

            leftInfo.appendChild(refSpan);
            leftInfo.appendChild(titleH6);
            leftInfo.appendChild(accDiv);

            headerRow.appendChild(leftInfo);
            headerRow.appendChild(buildStatusBadge(l.status));

            const metricsRow = document.createElement('div');
            metricsRow.className = 'row g-3 small mb-3';

            const metrics = [
                { label: 'Principal', value: formatCurrency(l.principal_amount), cls: 'fw-bold' },
                { label: 'Remaining', value: formatCurrency(l.remaining_balance), cls: 'fw-bold text-danger' },
                { label: 'Monthly EMI', value: formatCurrency(l.monthly_payment), cls: 'fw-bold' },
                { label: 'Rate / Term', value: `${l.interest_rate}% • ${Number(l.term_months || 0)} mo`, cls: 'fw-bold' },
            ];
            metrics.forEach((m) => {
                const col = document.createElement('div');
                col.className = 'col-6 col-md-3';
                const lbl = document.createElement('div');
                lbl.className = 'text-muted';
                lbl.textContent = m.label;
                const val = document.createElement('div');
                val.className = m.cls;
                val.textContent = m.value;
                col.appendChild(lbl);
                col.appendChild(val);
                metricsRow.appendChild(col);
            });

            card.appendChild(headerRow);
            card.appendChild(metricsRow);
            return card;
        }

        function renderPortfolio(loans) {
            if (!portfolioWrapper) return;

            // Preserve server-rendered approved loan cards so their PHP loan_repayment forms stay intact
            const preservedApproved = new Map();
            portfolioWrapper.querySelectorAll('[data-loan-id]').forEach((cardEl) => {
                if (cardEl.dataset.loanStatus === 'approved' && cardEl.dataset.loanId) {
                    preservedApproved.set(cardEl.dataset.loanId, cardEl);
                }
            });

            portfolioWrapper.textContent = '';

            if (!Array.isArray(loans) || loans.length === 0) {
                const empty = document.createElement('div');
                empty.className = 'text-center text-muted py-5 small';
                empty.id = 'loansEmptyState';
                empty.textContent = 'You have no loan applications yet. Use the form on the right to apply.';
                portfolioWrapper.appendChild(empty);
                return;
            }

            const list = document.createElement('div');
            list.className = 'd-grid gap-3';
            list.id = 'loansPortfolioList';

            loans.forEach((l) => {
                const existingApproved = l.status === 'approved' ? preservedApproved.get(String(l.id)) : null;
                if (existingApproved) {
                    list.appendChild(existingApproved);
                } else {
                    list.appendChild(buildLoanCard(l));
                }
            });

            portfolioWrapper.appendChild(list);
        }

        async function refreshPortfolio() {
            const res = await API.loans.list();
            const data = res || {};
            renderPortfolio(data.loans || []);
        }

        if (applyForm) {
            applyForm.addEventListener('submit', async (e) => {
                if (e.defaultPrevented) return;
                e.preventDefault();
                if (applyForm.dataset.submitting === '1') return;

                hideFeedback(feedbackEl);

                const payload = {
                    loan_type: (typeSelect ? typeSelect.value : 'personal').trim(),
                    account_id: Number(accountSelect ? accountSelect.value : 0),
                    principal_amount: Number(principalInput ? principalInput.value : 0),
                    term_months: Number(termInput ? termInput.value : 0),
                    purpose: (purposeInput ? purposeInput.value : '').trim(),
                };

                setFormBusy(applyForm, true, 'Submitting...');
                try {
                    const applyRes = await API.loans.apply(payload);
                    const createdLoan = applyRes ? applyRes.loan : null;

                    if (createdLoan && createdLoan.id) {
                        await API.loans.get(createdLoan.id);
                    }
                    await refreshPortfolio();

                    applyForm.reset();
                    if (principalInput) {
                        principalInput.dispatchEvent(new Event('input', { bubbles: true }));
                    }

                    const ref = createdLoan && createdLoan.loan_reference ? createdLoan.loan_reference : '';
                    const emi = createdLoan && createdLoan.monthly_payment !== undefined ? createdLoan.monthly_payment : 0;
                    showFeedback(
                        feedbackEl,
                        'success',
                        `Loan application ${ref} submitted! Estimated EMI: ${formatCurrency(emi)}/mo.`
                    );
                } catch (err) {
                    const msg = err && err.message ? err.message : 'Unable to submit loan application.';
                    showFeedback(feedbackEl, 'danger', msg);
                } finally {
                    setFormBusy(applyForm, false);
                }
            });
        }
    }

    if (typeof document !== 'undefined') {
        if (document.readyState === 'loading') {
            document.addEventListener('DOMContentLoaded', initLoansIntegration);
        } else {
            initLoansIntegration();
        }
    }

    if (typeof module !== 'undefined' && module.exports) {
        module.exports = { initLoansIntegration };
    }
}(typeof window !== 'undefined' ? window : globalThis));
