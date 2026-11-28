/**
 * FinSmart - Interactive Client-Side Behavior
 */

document.addEventListener('DOMContentLoaded', () => {
    const baseMeta = document.querySelector('meta[name="base-url"]');
    const baseUrl = baseMeta ? baseMeta.getAttribute('content') || '' : '';

    // 1. Toggle Password Visibility
    document.querySelectorAll('.toggle-password').forEach((btn) => {
        btn.addEventListener('click', () => {
            const targetId = btn.getAttribute('data-target');
            const input = targetId ? document.getElementById(targetId) : null;
            if (!input) return;

            const isPassword = input.getAttribute('type') === 'password';
            input.setAttribute('type', isPassword ? 'text' : 'password');
            const icon = btn.querySelector('i');
            if (icon) {
                icon.classList.toggle('bi-eye', !isPassword);
                icon.classList.toggle('bi-eye-slash', isPassword);
            }
        });
    });

    // 2. Demo Login Quick Fill
    document.querySelectorAll('.fill-demo-btn').forEach((btn) => {
        btn.addEventListener('click', () => {
            const emailInput = document.getElementById('email');
            const passInput = document.getElementById('password');
            if (emailInput && passInput) {
                emailInput.value = btn.getAttribute('data-email') || '';
                passInput.value = btn.getAttribute('data-pass') || '';
            }
        });
    });

    // 3. Copy Account Number to Clipboard
    document.querySelectorAll('.copy-btn').forEach((btn) => {
        btn.addEventListener('click', async () => {
            const text = btn.getAttribute('data-copy');
            if (!text) return;
            try {
                await navigator.clipboard.writeText(text);
                const icon = btn.querySelector('i');
                if (icon) {
                    icon.className = 'bi bi-check2 text-success';
                    setTimeout(() => {
                        icon.className = 'bi bi-copy';
                    }, 1500);
                }
            } catch (_) {
                // Clipboard permission unavailable
            }
        });
    });

    // 4. Shared EMI Helper
    const computeEmi = (principal, annualRate, months) => {
        if (principal <= 0 || months <= 0) return 0;
        const r = (annualRate / 100) / 12;
        if (r <= 0) return principal / months;
        const factor = Math.pow(1 + r, months);
        return (principal * r * factor) / (factor - 1);
    };

    const formatMoney = (val) => '$' + Number(val).toLocaleString('en-US', {
        minimumFractionDigits: 2,
        maximumFractionDigits: 2
    });

    // Landing Page EMI Calculator
    const calcAmount = document.getElementById('calcAmount');
    const calcRate = document.getElementById('calcRate');
    const calcMonths = document.getElementById('calcMonths');
    const updateLandingCalc = () => {
        if (!calcAmount || !calcRate || !calcMonths) return;
        const p = parseFloat(calcAmount.value) || 0;
        const rate = parseFloat(calcRate.value) || 0;
        const m = parseInt(calcMonths.value, 10) || 1;
        const emi = computeEmi(p, rate, m);
        const total = emi * m;
        const interest = Math.max(0, total - p);

        const emiEl = document.getElementById('calcEmiResult');
        const intEl = document.getElementById('calcInterestResult');
        const totEl = document.getElementById('calcTotalResult');
        if (emiEl) emiEl.textContent = formatMoney(emi);
        if (intEl) intEl.textContent = formatMoney(interest);
        if (totEl) totEl.textContent = formatMoney(total);
    };
    [calcAmount, calcRate, calcMonths].forEach((el) => {
        if (el) el.addEventListener('input', updateLandingCalc);
    });
    updateLandingCalc();

    // Customer Loan Application EMI Preview
    const loanTypeSelect = document.getElementById('loanTypeSelect');
    const loanPrincipalInput = document.getElementById('loanPrincipalInput');
    const loanTermInput = document.getElementById('loanTermInput');
    const loanEmiPreview = document.getElementById('loanEmiPreview');
    const updateLoanPreview = () => {
        if (!loanTypeSelect || !loanPrincipalInput || !loanTermInput || !loanEmiPreview) return;
        const opt = loanTypeSelect.options[loanTypeSelect.selectedIndex];
        const rate = parseFloat(opt?.getAttribute('data-rate') || '8.5');
        const p = parseFloat(loanPrincipalInput.value) || 0;
        const m = parseInt(loanTermInput.value, 10) || 12;
        loanEmiPreview.textContent = formatMoney(computeEmi(p, rate, m)) + '/mo';
    };
    [loanTypeSelect, loanPrincipalInput, loanTermInput].forEach((el) => {
        if (el) {
            el.addEventListener('input', updateLoanPreview);
            el.addEventListener('change', updateLoanPreview);
        }
    });
    updateLoanPreview();

    // 5. Live Recipient Account Lookup on Fund Transfer Page
    const toAccInput = document.getElementById('to_account_number');
    const verifyBtn = document.getElementById('verifyAccountBtn');
    const lookupResult = document.getElementById('accountLookupResult');

    const renderLookupStatus = (className, iconClass, text) => {
        if (!lookupResult) return;
        const span = document.createElement('span');
        span.className = className;
        if (iconClass) {
            const icon = document.createElement('i');
            icon.className = iconClass;
            span.appendChild(icon);
        }
        span.appendChild(document.createTextNode(text));
        lookupResult.replaceChildren(span);
    };

    const lookupAccount = async () => {
        if (!toAccInput || !lookupResult) return;
        const accNum = toAccInput.value.trim().toUpperCase();
        if (accNum.length < 6) {
            lookupResult.replaceChildren();
            return;
        }
        renderLookupStatus('text-muted', '', 'Checking FinSmart directory...');
        try {
            const resp = await fetch(`${baseUrl}/transactions/lookup_account.php?account_number=${encodeURIComponent(accNum)}`);
            const data = await resp.json();
            if (data.found) {
                const badgeClass = data.status === 'active' ? 'text-success fw-semibold' : 'text-danger fw-semibold';
                renderLookupStatus(
                    badgeClass,
                    'bi bi-check-circle-fill me-1',
                    `${data.holder_name} (${data.account_type} \u2022 ${data.status})`
                );
            } else {
                renderLookupStatus('text-danger', 'bi bi-exclamation-circle me-1', data.message || 'Account not found.');
            }
        } catch (_) {
            renderLookupStatus('text-muted', '', 'Unable to verify account right now.');
        }
    };

    if (verifyBtn) {
        verifyBtn.addEventListener('click', lookupAccount);
    }
    if (toAccInput) {
        toAccInput.addEventListener('blur', lookupAccount);
        if (toAccInput.value.trim() !== '') {
            lookupAccount();
        }
    }

    document.querySelectorAll('.quick-fill-account').forEach((btn) => {
        btn.addEventListener('click', () => {
            if (!toAccInput) return;
            toAccInput.value = btn.getAttribute('data-account') || '';
            lookupAccount();
        });
    });

    // 6. Confirmation Prompt for Financial / Admin Actions
    document.querySelectorAll('form.needs-confirm').forEach((form) => {
        form.addEventListener('submit', (e) => {
            const msg = form.getAttribute('data-confirm') || 'Are you sure you want to proceed?';
            if (!window.confirm(msg)) {
                e.preventDefault();
            }
        });
    });
});
