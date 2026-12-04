/**
 * FinSmart - Customer Deposit Frontend REST API Integration (Phase 5.4 - Module 2)
 *
 * Connects customer/deposit_withdraw.php (#depositSectionRoot, #depositForm)
 * to POST /api/v1/transactions/deposit.php via window.FinSmartAPI.transactions.deposit(),
 * while preserving the PHP POST fallback (transactions/process.php) and leaving
 * Withdraw, Transfer, and Bill Payment untouched.
 */

(function (global) {
    'use strict';

    function setFormBusy(form, submitBtn, busy, busyLabel) {
        if (!form) return;
        form.dataset.submitting = busy ? '1' : '0';
        const btn = submitBtn || form.querySelector('button[type="submit"], input[type="submit"]');
        if (!btn) return;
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
    }

    function showErrorFeedback(el, message) {
        if (!el) return;
        el.className = 'alert alert-danger border-0 small py-2 mb-3';
        el.textContent = String(message || 'Deposit could not be completed.');
    }

    function showSuccessFeedback(el, result, receiptUrl) {
        if (!el) return;
        el.className = result.low_balance_warning
            ? 'alert alert-warning border-0 small py-2 mb-3'
            : 'alert alert-success border-0 small py-2 mb-3';
        el.textContent = '';

        const titleDiv = document.createElement('div');
        titleDiv.className = 'fw-semibold mb-1';
        titleDiv.textContent = `Deposit completed: ${String(result.formatted_amount || '')} into ${String(result.account_number || '')}`;

        const metaDiv = document.createElement('div');
        metaDiv.className = 'mb-2';
        metaDiv.appendChild(document.createTextNode('Reference: '));
        const refCode = document.createElement('span');
        refCode.className = 'font-mono fw-semibold';
        refCode.textContent = String(result.reference_no || '');
        metaDiv.appendChild(refCode);
        if (result.formatted_balance_after) {
            metaDiv.appendChild(document.createTextNode(` • Balance: ${String(result.formatted_balance_after)}`));
        }

        if (result.low_balance_warning) {
            const warnDiv = document.createElement('div');
            warnDiv.className = 'text-danger fw-semibold mb-2';
            warnDiv.textContent = `Warning: Account balance remains below threshold (${String(result.formatted_balance_after || '')}).`;
            el.appendChild(titleDiv);
            el.appendChild(metaDiv);
            el.appendChild(warnDiv);
        } else {
            el.appendChild(titleDiv);
            el.appendChild(metaDiv);
        }

        if (receiptUrl) {
            const link = document.createElement('a');
            link.href = receiptUrl;
            link.className = 'btn btn-sm btn-outline-success rounded-pill px-3 fw-semibold';
            const ic = document.createElement('i');
            ic.className = 'bi bi-printer me-1';
            link.appendChild(ic);
            link.appendChild(document.createTextNode(' View / Print Receipt'));
            el.appendChild(link);
        }
    }

    function hideFeedback(el) {
        if (!el) return;
        el.className = 'd-none';
        el.textContent = '';
    }

    function isUncertainOutcomeError(err) {
        if (!err || typeof err !== 'object') return true;
        if (err.code === 'NETWORK_ERROR' || err.code === 'INVALID_JSON') return true;
        if (err.status === 0 || err.status === 408 || err.status >= 500) return true;
        return false;
    }

    function initDepositIntegration() {
        const API = global.FinSmartAPI;
        const root = document.getElementById('depositSectionRoot');
        const depositForm = document.getElementById('depositForm');
        if (!API || !API.transactions || !root || !depositForm || typeof document === 'undefined') {
            return;
        }

        const baseMeta = document.querySelector('meta[name="base-url"]');
        const baseUrl = (baseMeta ? baseMeta.getAttribute('content') || '' : '').replace(/\/+$/, '');

        const feedbackEl = document.getElementById('depositApiFeedback');
        const accountSelect = document.getElementById('depositAccountId');
        const amountInput = document.getElementById('depositAmountInput');
        const categorySelect = document.getElementById('depositCategorySelect');
        const descInput = document.getElementById('depositDescriptionInput');
        const submitBtn = document.getElementById('depositSubmitBtn');

        let activeSubmission = null;

        function buildFingerprint(accountId, amountRaw, category, description) {
            return JSON.stringify([accountId, String(amountRaw), String(category), String(description)]);
        }

        function refreshAccountSelectOptions(accounts) {
            if (!accountSelect || !Array.isArray(accounts)) return;
            const prevValue = accountSelect.value;
            const byId = new Map(accounts.map((a) => [String(a.id), a]));

            Array.from(accountSelect.options).forEach((opt) => {
                const matched = byId.get(String(opt.value));
                if (matched) {
                    const typeStr = String(matched.account_type || '');
                    const labelType = typeStr.charAt(0).toUpperCase() + typeStr.slice(1);
                    opt.textContent = `${labelType} (${matched.account_number} • ${matched.formatted_balance})`;
                }
            });
            if (prevValue) {
                accountSelect.value = prevValue;
            }
        }

        async function refreshAfterDepositSuccess() {
            const tasks = [];
            if (API.accounts && typeof API.accounts.list === 'function') {
                tasks.push(
                    API.accounts.list().then((accData) => {
                        if (accData && Array.isArray(accData.accounts)) {
                            refreshAccountSelectOptions(accData.accounts);
                        }
                    })
                );
            }
            if (API.dashboard && typeof API.dashboard.get === 'function') {
                tasks.push(API.dashboard.get());
            }
            if (API.transactions && typeof API.transactions.list === 'function') {
                tasks.push(API.transactions.list({ page: 1, per_page: 5 }));
            }
            await Promise.allSettled(tasks);
        }

        depositForm.addEventListener('submit', async (e) => {
            if (e.defaultPrevented) return;
            e.preventDefault();

            if (depositForm.dataset.submitting === '1') {
                return;
            }

            hideFeedback(feedbackEl);

            const accountId = Number(accountSelect ? accountSelect.value : 0);
            const amountRaw = amountInput ? amountInput.value.trim() : '';
            const amountNum = Number(amountRaw);
            const category = (categorySelect ? categorySelect.value : 'Others').trim();
            const description = descInput ? descInput.value.trim() : '';

            if (!Number.isInteger(accountId) || accountId <= 0) {
                showErrorFeedback(feedbackEl, 'Please select a valid active deposit account.');
                return;
            }

            const fingerprint = buildFingerprint(accountId, amountRaw, category, description);
            let idempotencyKey;
            if (activeSubmission && activeSubmission.fingerprint === fingerprint) {
                idempotencyKey = activeSubmission.idempotencyKey;
            } else {
                idempotencyKey = API.createIdempotencyKey();
                activeSubmission = { fingerprint, idempotencyKey };
            }

            const payload = {
                account_id: accountId,
                amount: amountNum,
                category,
            };
            if (description !== '') {
                payload.description = description;
            }

            setFormBusy(depositForm, submitBtn, true, 'Processing...');
            try {
                const result = await API.transactions.deposit(payload, { idempotencyKey });

                // Clear key immediately after confirmed server completion so next deposit uses a new key
                activeSubmission = null;

                if (amountInput) amountInput.value = '';
                if (descInput) descInput.value = '';

                const ref = result && result.reference_no ? String(result.reference_no) : '';
                const receiptUrl = ref ? `${baseUrl}/receipts/view.php?ref=${encodeURIComponent(ref)}` : '';
                showSuccessFeedback(feedbackEl, result || {}, receiptUrl);

                await refreshAfterDepositSuccess();

                if (typeof global.CustomEvent === 'function' && typeof global.dispatchEvent === 'function') {
                    global.dispatchEvent(new global.CustomEvent('finsmart:deposit-completed', { detail: result }));
                }
            } catch (err) {
                if (!isUncertainOutcomeError(err)) {
                    activeSubmission = null;
                }
                const msg = err && err.message ? err.message : 'Unable to process deposit right now.';
                showErrorFeedback(feedbackEl, msg);
            } finally {
                setFormBusy(depositForm, submitBtn, false);
            }
        });
    }

    if (typeof document !== 'undefined') {
        if (document.readyState === 'loading') {
            document.addEventListener('DOMContentLoaded', initDepositIntegration);
        } else {
            initDepositIntegration();
        }
    }

    if (typeof module !== 'undefined' && module.exports) {
        module.exports = { initDepositIntegration };
    }
}(typeof window !== 'undefined' ? window : globalThis));
