/**
 * FinSmart REST API v1 - Portal Fetch Client
 *
 * Provides standardized JSON communication with /api/v1/*.php using fetch(),
 * same-origin session cookies, in-memory CSRF token management, controlled
 * single-retry on 403 CSRF_INVALID, and Idempotency-Key support for financial
 * transactions. Never stores secrets in localStorage or sessionStorage.
 */

(function (global) {
    'use strict';

    const STATE_CHANGING_METHODS = new Set(['POST', 'PUT', 'PATCH', 'DELETE']);

    class FinSmartApiError extends Error {
        constructor(message, status, code, payload, details) {
            super(message);
            this.name = 'FinSmartApiError';
            this.status = typeof status === 'number' ? status : 0;
            this.code = code || 'API_ERROR';
            this.payload = payload || null;
            this.details = details || (payload && payload.error && payload.error.details) || null;
        }
    }

    let cachedCsrfToken = null;
    let csrfInFlightPromise = null;

    function resolveBaseUrl(customBaseUrl) {
        if (typeof customBaseUrl === 'string') {
            return customBaseUrl.replace(/\/+$/, '');
        }
        if (typeof document !== 'undefined') {
            const meta = document.querySelector('meta[name="base-url"]');
            if (meta) {
                return (meta.getAttribute('content') || '').replace(/\/+$/, '');
            }
        }
        return '';
    }

    function buildUrl(baseUrl, endpoint, params) {
        const cleanEndpoint = String(endpoint || '').replace(/^\/+/, '');
        const path = `${baseUrl}/api/v1/${cleanEndpoint}`;
        if (!params || typeof params !== 'object') {
            return path;
        }

        const search = new URLSearchParams();
        Object.entries(params).forEach(([key, value]) => {
            if (value !== undefined && value !== null && String(value).trim() !== '') {
                search.append(key, String(value));
            }
        });

        const qs = search.toString();
        return qs ? `${path}?${qs}` : path;
    }

    function createIdempotencyKey() {
        const cryptoObj = global.crypto;
        if (cryptoObj && typeof cryptoObj.randomUUID === 'function') {
            return `fs-${cryptoObj.randomUUID()}`;
        }
        if (cryptoObj && typeof cryptoObj.getRandomValues === 'function') {
            const bytes = new Uint8Array(16);
            cryptoObj.getRandomValues(bytes);
            const hex = Array.from(bytes, (b) => b.toString(16).padStart(2, '0')).join('');
            return `fs-${hex}`;
        }
        const rand = Math.random().toString(36).slice(2, 12);
        return `fs-${Date.now().toString(36)}-${rand}`;
    }

    function clearCsrfToken() {
        cachedCsrfToken = null;
    }

    async function parseJsonSafe(response) {
        try {
            return await response.json();
        } catch (_) {
            throw new FinSmartApiError(
                'Invalid JSON response received from FinSmart API.',
                response.status,
                'INVALID_JSON',
                null,
                null
            );
        }
    }

    function buildApiError(response, data) {
        const errInfo = (data && data.error) || {};
        return new FinSmartApiError(
            errInfo.message || `Request failed with status ${response.status}`,
            response.status,
            errInfo.code || 'HTTP_ERROR',
            data,
            errInfo.details || null
        );
    }

    async function getCsrfToken(options) {
        const opts = options || {};
        if (!opts.forceRefresh && cachedCsrfToken) {
            return cachedCsrfToken;
        }
        if (!opts.forceRefresh && csrfInFlightPromise) {
            return csrfInFlightPromise;
        }

        const fetchPromise = (async () => {
            const baseUrl = resolveBaseUrl(opts.baseUrl);
            const url = buildUrl(baseUrl, 'auth/csrf.php', null);
            let response;
            try {
                response = await fetch(url, {
                    method: 'GET',
                    credentials: 'same-origin',
                    headers: {
                        Accept: 'application/json',
                    },
                });
            } catch (_) {
                throw new FinSmartApiError(
                    'Network error while retrieving CSRF token.',
                    0,
                    'NETWORK_ERROR',
                    null,
                    null
                );
            }

            const data = await parseJsonSafe(response);
            if (!response.ok || !data || data.success !== true || !data.data || !data.data.csrf_token) {
                throw buildApiError(response, data);
            }

            cachedCsrfToken = String(data.data.csrf_token);
            return cachedCsrfToken;
        })();

        csrfInFlightPromise = fetchPromise;
        try {
            return await fetchPromise;
        } finally {
            if (csrfInFlightPromise === fetchPromise) {
                csrfInFlightPromise = null;
            }
        }
    }

    async function executeRequest(method, endpoint, options, hasRetriedCsrf) {
        const opts = options || {};
        const upperMethod = String(method || 'GET').toUpperCase();
        const isWrite = STATE_CHANGING_METHODS.has(upperMethod);
        const baseUrl = resolveBaseUrl(opts.baseUrl);
        const url = buildUrl(baseUrl, endpoint, opts.params);

        const headers = {
            Accept: 'application/json',
            ...(opts.headers || {}),
        };

        let bodyPayload;
        if (isWrite && opts.body !== undefined && opts.body !== null) {
            headers['Content-Type'] = 'application/json';
            bodyPayload = JSON.stringify(opts.body);
        }

        if (isWrite && opts.skipCsrf !== true) {
            const token = await getCsrfToken({
                baseUrl: opts.baseUrl,
                forceRefresh: hasRetriedCsrf === true,
            });
            headers['X-CSRF-Token'] = token;
        }

        if (opts.idempotencyKey) {
            headers['Idempotency-Key'] = String(opts.idempotencyKey);
        }

        const fetchOptions = {
            method: upperMethod,
            credentials: 'same-origin',
            headers,
        };
        if (bodyPayload !== undefined) {
            fetchOptions.body = bodyPayload;
        }

        let response;
        try {
            response = await fetch(url, fetchOptions);
        } catch (_) {
            // Never retry automatically on uncertain network failures
            throw new FinSmartApiError(
                'Network error while communicating with FinSmart API.',
                0,
                'NETWORK_ERROR',
                null,
                null
            );
        }

        const data = await parseJsonSafe(response);

        // One controlled CSRF refresh & retry ONLY on explicit 403 CSRF_INVALID
        if (
            !hasRetriedCsrf
            && isWrite
            && opts.skipCsrf !== true
            && response.status === 403
            && data
            && data.error
            && data.error.code === 'CSRF_INVALID'
        ) {
            clearCsrfToken();
            return executeRequest(upperMethod, endpoint, opts, true);
        }

        if (!response.ok || !data || data.success !== true) {
            throw buildApiError(response, data);
        }

        return data.data;
    }

    function request(method, endpoint, options) {
        return executeRequest(method, endpoint, options, false);
    }

    function withIdempotency(options) {
        const opts = options ? { ...options } : {};
        if (!opts.idempotencyKey) {
            opts.idempotencyKey = createIdempotencyKey();
        }
        return opts;
    }

    const FinSmartAPI = {
        FinSmartApiError,
        request,
        getCsrfToken,
        clearCsrfToken,
        createIdempotencyKey,

        getIndex(options) {
            return request('GET', 'index.php', options);
        },

        // Backward-compatible top-level read aliases
        getAccounts(params, options) {
            return FinSmartAPI.accounts.list(params, options);
        },

        getTransactions(params, options) {
            return FinSmartAPI.transactions.list(params, options);
        },

        getDashboard(params, options) {
            return FinSmartAPI.dashboard.get(params, options);
        },

        auth: {
            csrf(options) {
                return getCsrfToken(options);
            },
            async login(payload, options) {
                const data = await request('POST', 'auth/login.php', { ...(options || {}), body: payload });
                clearCsrfToken();
                return data;
            },
            register(payload, options) {
                return request('POST', 'auth/register.php', { ...(options || {}), body: payload });
            },
            me(options) {
                return request('GET', 'auth/me.php', options);
            },
            async logout(options) {
                const data = await request('POST', 'auth/logout.php', options);
                clearCsrfToken();
                return data;
            },
        },

        accounts: {
            list(params, options) {
                return request('GET', 'accounts.php', { ...(options || {}), params });
            },
            get(accountId, options) {
                return request('GET', 'accounts.php', {
                    ...(options || {}),
                    params: { account_id: accountId },
                });
            },
        },

        transactions: {
            list(params, options) {
                return request('GET', 'transactions.php', { ...(options || {}), params });
            },
            deposit(payload, options) {
                return request('POST', 'transactions/deposit.php', {
                    ...withIdempotency(options),
                    body: payload,
                });
            },
            withdraw(payload, options) {
                return request('POST', 'transactions/withdraw.php', {
                    ...withIdempotency(options),
                    body: payload,
                });
            },
            transfer(payload, options) {
                return request('POST', 'transactions/transfer.php', {
                    ...withIdempotency(options),
                    body: payload,
                });
            },
            billPayment(payload, options) {
                return request('POST', 'transactions/bill-payment.php', {
                    ...withIdempotency(options),
                    body: payload,
                });
            },
        },

        dashboard: {
            get(params, options) {
                return request('GET', 'dashboard.php', { ...(options || {}), params });
            },
        },

        goals: {
            list(options) {
                return request('GET', 'goals.php', options);
            },
            get(id, options) {
                return request('GET', 'goals.php', { ...(options || {}), params: { id } });
            },
            create(payload, options) {
                return request('POST', 'goals.php', { ...(options || {}), body: payload });
            },
            update(id, payload, options) {
                return request('PUT', 'goals.php', { ...(options || {}), params: { id }, body: payload });
            },
            patch(id, payload, options) {
                return request('PATCH', 'goals.php', { ...(options || {}), params: { id }, body: payload });
            },
            addSavings(id, amount, options) {
                return request('PATCH', 'goals.php', {
                    ...(options || {}),
                    params: { id },
                    body: { action: 'add_savings', amount },
                });
            },
            remove(id, options) {
                return request('DELETE', 'goals.php', { ...(options || {}), params: { id } });
            },
        },

        budgets: {
            list(params, options) {
                return request('GET', 'budgets.php', { ...(options || {}), params });
            },
            get(id, options) {
                return request('GET', 'budgets.php', { ...(options || {}), params: { id } });
            },
            create(payload, options) {
                return request('POST', 'budgets.php', { ...(options || {}), body: payload });
            },
            update(id, payload, options) {
                return request('PUT', 'budgets.php', { ...(options || {}), params: { id }, body: payload });
            },
            patch(id, payload, options) {
                return request('PATCH', 'budgets.php', { ...(options || {}), params: { id }, body: payload });
            },
            remove(id, options) {
                return request('DELETE', 'budgets.php', { ...(options || {}), params: { id } });
            },
        },

        scheduledTransfers: {
            list(params, options) {
                return request('GET', 'scheduled-transfers.php', { ...(options || {}), params });
            },
            get(id, options) {
                return request('GET', 'scheduled-transfers.php', { ...(options || {}), params: { id } });
            },
            create(payload, options) {
                return request('POST', 'scheduled-transfers.php', { ...(options || {}), body: payload });
            },
            updateStatus(id, status, options) {
                return request('PATCH', 'scheduled-transfers.php', {
                    ...(options || {}),
                    params: { id },
                    body: { status },
                });
            },
            pause(id, options) {
                return FinSmartAPI.scheduledTransfers.updateStatus(id, 'paused', options);
            },
            resume(id, options) {
                return FinSmartAPI.scheduledTransfers.updateStatus(id, 'active', options);
            },
            cancel(id, options) {
                return FinSmartAPI.scheduledTransfers.updateStatus(id, 'cancelled', options);
            },
            remove(id, options) {
                return request('DELETE', 'scheduled-transfers.php', { ...(options || {}), params: { id } });
            },
        },

        notifications: {
            list(params, options) {
                return request('GET', 'notifications.php', { ...(options || {}), params });
            },
            get(id, options) {
                return request('GET', 'notifications.php', { ...(options || {}), params: { id } });
            },
            markRead(id, options) {
                return request('PATCH', 'notifications.php', { ...(options || {}), params: { id }, body: {} });
            },
            markAllRead(options) {
                return request('PATCH', 'notifications.php', {
                    ...(options || {}),
                    body: { mark_all: true },
                });
            },
        },

        profile: {
            get(options) {
                return request('GET', 'profile.php', options);
            },
            update(payload, options) {
                return request('PUT', 'profile.php', { ...(options || {}), body: payload });
            },
            patch(payload, options) {
                return request('PATCH', 'profile.php', { ...(options || {}), body: payload });
            },
        },

        loans: {
            list(options) {
                return request('GET', 'loans.php', options);
            },
            get(id, options) {
                return request('GET', 'loans.php', { ...(options || {}), params: { id } });
            },
            apply(payload, options) {
                return request('POST', 'loans.php', { ...(options || {}), body: payload });
            },
        },

        support: {
            list(options) {
                return request('GET', 'support.php', options);
            },
            get(id, options) {
                return request('GET', 'support.php', { ...(options || {}), params: { id } });
            },
            create(payload, options) {
                return request('POST', 'support.php', { ...(options || {}), body: payload });
            },
            update(id, payload, options) {
                return request('PATCH', 'support.php', { ...(options || {}), params: { id }, body: payload });
            },
        },
    };

    global.FinSmartAPI = FinSmartAPI;
})(typeof window !== 'undefined' ? window : globalThis);
