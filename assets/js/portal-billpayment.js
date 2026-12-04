/**
 * FinSmart - Customer Bill Payment Frontend REST API Integration (Phase 5.4 - Module 5)
 *
 * Connects customer/deposit_withdraw.php (#billSectionRoot, #billPaymentForm)
 * to POST /api/v1/transactions/bill-payment.php via window.FinSmartAPI.transactions.billPayment(),
 * while preserving the PHP POST fallback (transactions/process.php), confirmation prompt,
 * and leaving Deposit, Withdraw, and Transfer integrations untouched.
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
        el.textContent = String(message || 'Bill payment could not be completed.');
    }

    function showSuccessFeedback(el, result, receiptUrl) {
        if (!el) return;
        const isWarn = Boolean(result.low_balance_warning || (result.fraud_status && result.fraud_status.flagged));
        el.className = isWarn
            ? 'alert alert-warning border-0 small py-2 mb-3'
            : 'alert alert-success border-0 small py-2 mb-3';
        el.textContent = '';

        const titleDiv = document.createElement('div');
        titleDiv.className = 'fw-semibold mb-1';
        titleDiv.textContent = `Bill payment processed: ${String(result.formatted_amount || '')} (${String(result.category || 'Bills')})`;

        if (result.description) {
            const descDiv = document.createElement('div');
            descDiv.className = 'mb-1';
            descDiv.textContent = String(result.description);
            el.appendChild(titleDiv);
            el.appendChild(descDiv);
        } else {
            el.appendChild(titleDiv);
        }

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
        el.appendChild(metaDiv);

        if (result.low_balance_warning) {
            const warnDiv = document.createElement('div');
            warnDiv.className = 'text-danger fw-semibold mb-1';
            warnDiv.textContent = `Warning: Account balance is below 500 BDT (${String(result.formatted_balance_after || '')}).`;
            el.appendChild(warnDiv);
        }

        if (result.fraud_status && result.fraud_status.flagged) {
            const fraudDiv = document.createElement('div');
            fraudDiv.className = 'text-warning-emphasis fw-semibold mb-2';
            fraudDiv.textContent = `Security Notice: Flagged for review (${String(result.fraud_status.label || 'Flagged')}).`;
            el.appendChild(fraudDiv);
        }

        if (receiptUrl) {
            const link = document.createElement('a');
            link.href = receiptUrl;
            link.className = 'btn btn-sm btn-outline-primary rounded-pill px-3 fw-semibold';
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

    function initBillPaymentIntegration() {
        const API = global.FinSmartAPI;
        const root = document.getElementById('billSectionRoot');
        const billForm = document.getElementById('billPaymentForm');
        if (!API || !API.transactions || !root || !billForm || typeof document === 'undefined') {
            return;
        }

        const baseMeta = document.querySelector('meta[name="base-url"]');
        const baseUrl = (baseMeta ? baseMeta.getAttribute('content') || '' : '').replace(/\/+$/, '');

        const feedbackEl = document.getElementById('billApiFeedback');
        const accountSelect = document.getElementById('billAccountId');
        const billerInput = document.getElementById('billBillerNameInput');
        const amountInput = document.getElementById('billAmountInput');
        const categorySelect = document.getElementById('billCategorySelect');
        const descInput = document.getElementById('billDescriptionInput');
        const submitBtn = document.getElementById('billSubmitBtn');

        let activeSubmission = null;

        function buildFingerprint(accountId, billerName, amountRaw, category, description) {
            return JSON.stringify([accountId, String(billerName), String(amountRaw), String(category), String(description)]);
        }

        function refreshBillSelectOptions(accounts) {
            if (!accountSelect || !Array.isArray(accounts)) return;
            const prevValue = accountSelect.value;
            const byId = new Map(accounts.map((a) => [String(a.id), a]));

            Array.from(accountSelect.options).forEach((opt) => {
                const matched = byId.get(String(opt.value));
                if (matched) {
                    const typeStr = String(matched.account_type || '');
                    const labelType = typeStr.charAt(0).toUpperCase() + typeStr.slice(1);
                    opt.textContent = `${labelType} (${matched.formatted_balance})`;
                }
            });
            if (prevValue) {
                accountSelect.value = prevValue;
            }
        }

        async function refreshAfterBillSuccess() {
            const tasks = [];
            if (API.accounts && typeof API.accounts.list === 'function') {
                tasks.push(
                    API.accounts.list().then((accData) => {
                        if (accData && Array.isArray(accData.accounts)) {
                            refreshBillSelectOptions(accData.accounts);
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

        // Delegate at #billSectionRoot so script.js .needs-confirm runs first
        root.addEventListener('submit', async (e) => {
            const target = e.target;
            if (target !== billForm && (!target || target.id !== 'billPaymentForm')) {
                return;
            }
            if (e.defaultPrevented) {
                return;
            }
            e.preventDefault();

            if (billForm.dataset.submitting === '1') {
                return;
            }

            hideFeedback(feedbackEl);

            const accountId = Number(accountSelect ? accountSelect.value : 0);
            const billerName = billerInput ? billerInput.value.trim() : '';
            const amountRaw = amountInput ? amountInput.value.trim() : '';
            const amountNum = Number(amountRaw);
            const category = (categorySelect ? categorySelect.value : 'Bills').trim();
            const description = descInput ? descInput.value.trim() : '';

            if (!Number.isInteger(accountId) || accountId <= 0) {
                showErrorFeedback(feedbackEl, 'Please select a valid active payment account.');
                return;
            }

            const fingerprint = buildFingerprint(accountId, billerName, amountRaw, category, description);
            let idempotencyKey;
            if (activeSubmission && activeSubmission.fingerprint === fingerprint) {
                idempotencyKey = activeSubmission.idempotencyKey;
            } else {
                idempotencyKey = API.createIdempotencyKey();
                activeSubmission = { fingerprint, idempotencyKey };
            }

            const payload = {
                account_id: accountId,
                biller_name: billerName,
                amount: amountNum,
                category,
            };
            if (description !== '') {
                payload.description = description;
            }

            setFormBusy(billForm, submitBtn, true, 'Paying...');
            try {
                const result = await API.transactions.billPayment(payload, { idempotencyKey });

                // Clear key immediately after confirmed server completion so next payment gets a new key
                activeSubmission = null;

                if (billerInput) billerInput.value = '';
                if (amountInput) amountInput.value = '';
                if (descInput) descInput.value = '';

                const ref = result && result.reference_no ? String(result.reference_no) : '';
                const receiptUrl = ref ? `${baseUrl}/receipts/view.php?ref=${encodeURIComponent(ref)}` : '';
                showSuccessFeedback(feedbackEl, result || {}, receiptUrl);

                await refreshAfterBillSuccess();

                if (typeof global.CustomEvent === 'function' && typeof global.dispatchEvent === 'function') {
                    global.dispatchEvent(new global.CustomEvent('finsmart:bill-payment-completed', { detail: result }));
                }
            } catch (err) {
                if (!isUncertainOutcomeError(err)) {
                    activeSubmission = null;
                }
                const msg = err && err.message ? err.message : 'Unable to process bill payment right now.';
                showErrorFeedback(feedbackEl, msg);
            } finally {
                setFormBusy(billForm, submitBtn, false);
            }
        });
    }

    if (typeof document !== 'undefined') {
        if (document.readyState === 'loading') {
            document.addEventListener('DOMContentLoaded', initBillPaymentIntegration);
        } else {
            initBillPaymentIntegration();
        }
    }

    if (typeof module !== 'undefined' && module.exports) {
        module.exports = { initBillPaymentIntegration };
    }
}(typeof window !== 'undefined' ? window : globalThis));
