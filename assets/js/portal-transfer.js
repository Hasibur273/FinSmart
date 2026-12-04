/**
 * FinSmart - Customer Fund Transfer Frontend REST API Integration (Phase 5.4 - Module 4)
 *
 * Connects customer/transfer.php (#transferSectionRoot, #transferForm)
 * to POST /api/v1/transactions/transfer.php via window.FinSmartAPI.transactions.transfer(),
 * while preserving the PHP POST fallback (transactions/process.php), confirmation prompt,
 * recipient lookup, and immediate-transfer atomic P2P semantics.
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
        el.textContent = String(message || 'Fund transfer could not be completed.');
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
        const destLabel = result.recipient_name
            ? `${result.recipient_name} (${result.to_account_number || ''})`
            : String(result.to_account_number || '');
        titleDiv.textContent = `Transfer sent: ${String(result.formatted_amount || '')} to ${destLabel}`;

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

        el.appendChild(titleDiv);
        el.appendChild(metaDiv);

        if (result.low_balance_warning) {
            const warnDiv = document.createElement('div');
            warnDiv.className = 'text-danger fw-semibold mb-1';
            warnDiv.textContent = `Warning: Source account balance is below 500 BDT (${String(result.formatted_balance_after || '')}).`;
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

    function initTransferIntegration() {
        const API = global.FinSmartAPI;
        const root = document.getElementById('transferSectionRoot');
        const transferForm = document.getElementById('transferForm');
        if (!API || !API.transactions || !root || !transferForm || typeof document === 'undefined') {
            return;
        }

        const baseMeta = document.querySelector('meta[name="base-url"]');
        const baseUrl = (baseMeta ? baseMeta.getAttribute('content') || '' : '').replace(/\/+$/, '');

        const feedbackEl = document.getElementById('transferApiFeedback');
        const fromSelect = document.getElementById('from_account_id');
        const toInput = document.getElementById('to_account_number');
        const lookupResult = document.getElementById('accountLookupResult');
        const amountInput = document.getElementById('amount');
        const categorySelect = document.getElementById('category');
        const descInput = document.getElementById('description');
        const submitBtn = document.getElementById('transferSubmitBtn');

        let activeSubmission = null;

        function buildFingerprint(fromId, toNumber, amountRaw, category, description) {
            return JSON.stringify([fromId, String(toNumber), String(amountRaw), String(category), String(description)]);
        }

        function refreshAccountViews(accounts) {
            if (!Array.isArray(accounts)) return;
            const byId = new Map(accounts.map((a) => [String(a.id), a]));

            if (fromSelect) {
                const prevValue = fromSelect.value;
                Array.from(fromSelect.options).forEach((opt) => {
                    const matched = byId.get(String(opt.value));
                    if (matched) {
                        const typeStr = String(matched.account_type || '');
                        const labelType = typeStr.charAt(0).toUpperCase() + typeStr.slice(1);
                        opt.textContent = `${labelType} (${matched.account_number}) — Balance: ${matched.formatted_balance}`;
                    }
                });
                if (prevValue) {
                    fromSelect.value = prevValue;
                }
            }

            if (typeof root.querySelectorAll === 'function') {
                root.querySelectorAll('[data-own-account-balance-id]').forEach((span) => {
                    const accId = span.getAttribute('data-own-account-balance-id');
                    const matched = byId.get(String(accId));
                    if (matched && matched.formatted_balance) {
                        span.textContent = matched.formatted_balance;
                    }
                });
            }
        }

        async function refreshAfterTransferSuccess() {
            const tasks = [];
            if (API.accounts && typeof API.accounts.list === 'function') {
                tasks.push(
                    API.accounts.list().then((accData) => {
                        if (accData && Array.isArray(accData.accounts)) {
                            refreshAccountViews(accData.accounts);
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

        // Delegate at #transferSectionRoot so script.js .needs-confirm runs first
        root.addEventListener('submit', async (e) => {
            const target = e.target;
            if (target !== transferForm && (!target || target.id !== 'transferForm')) {
                return;
            }
            if (e.defaultPrevented) {
                return;
            }
            e.preventDefault();

            if (transferForm.dataset.submitting === '1') {
                return;
            }

            hideFeedback(feedbackEl);

            const fromAccountId = Number(fromSelect ? fromSelect.value : 0);
            const toAccountNumber = (toInput ? toInput.value : '').trim().toUpperCase();
            const amountRaw = amountInput ? amountInput.value.trim() : '';
            const amountNum = Number(amountRaw);
            const category = (categorySelect ? categorySelect.value : 'Others').trim();
            const description = descInput ? descInput.value.trim() : '';

            if (!Number.isInteger(fromAccountId) || fromAccountId <= 0) {
                showErrorFeedback(feedbackEl, 'Please select a valid active source account.');
                return;
            }

            const fingerprint = buildFingerprint(fromAccountId, toAccountNumber, amountRaw, category, description);
            let idempotencyKey;
            if (activeSubmission && activeSubmission.fingerprint === fingerprint) {
                idempotencyKey = activeSubmission.idempotencyKey;
            } else {
                idempotencyKey = API.createIdempotencyKey();
                activeSubmission = { fingerprint, idempotencyKey };
            }

            const payload = {
                from_account_id: fromAccountId,
                to_account_number: toAccountNumber,
                amount: amountNum,
                category,
            };
            if (description !== '') {
                payload.description = description;
            }

            setFormBusy(transferForm, submitBtn, true, 'Sending...');
            try {
                const result = await API.transactions.transfer(payload, { idempotencyKey });

                // Clear key immediately after confirmed completion so next transfer gets a new key
                activeSubmission = null;

                if (toInput) toInput.value = '';
                if (amountInput) amountInput.value = '';
                if (descInput) descInput.value = '';
                if (lookupResult && typeof lookupResult.replaceChildren === 'function') {
                    lookupResult.replaceChildren();
                } else if (lookupResult) {
                    lookupResult.textContent = '';
                }

                const ref = result && result.reference_no ? String(result.reference_no) : '';
                const receiptUrl = ref ? `${baseUrl}/receipts/view.php?ref=${encodeURIComponent(ref)}` : '';
                showSuccessFeedback(feedbackEl, result || {}, receiptUrl);

                await refreshAfterTransferSuccess();

                if (typeof global.CustomEvent === 'function' && typeof global.dispatchEvent === 'function') {
                    global.dispatchEvent(new global.CustomEvent('finsmart:transfer-completed', { detail: result }));
                }
            } catch (err) {
                if (!isUncertainOutcomeError(err)) {
                    activeSubmission = null;
                }
                const msg = err && err.message ? err.message : 'Unable to complete fund transfer right now.';
                showErrorFeedback(feedbackEl, msg);
            } finally {
                setFormBusy(transferForm, submitBtn, false);
            }
        });
    }

    if (typeof document !== 'undefined') {
        if (document.readyState === 'loading') {
            document.addEventListener('DOMContentLoaded', initTransferIntegration);
        } else {
            initTransferIntegration();
        }
    }

    if (typeof module !== 'undefined' && module.exports) {
        module.exports = { initTransferIntegration };
    }
}(typeof window !== 'undefined' ? window : globalThis));
