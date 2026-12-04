/**
 * FinSmart - Non-Monetary Customer Portal REST API Integration (Step 5.2)
 *
 * Progressively connects Notifications, Customer Profile (KYC), and Support
 * Tickets to /api/v1/*.php via window.FinSmartAPI while keeping native PHP
 * form handlers intact as fallbacks. Password changes remain on PHP POST.
 */

(function (global) {
    'use strict';

    function showFeedback(el, type, message) {
        if (!el) return;
        el.className = `alert alert-${type} border-0 small py-2 mb-3`;
        el.textContent = String(message || '');
    }

    function clearFeedback(el) {
        if (!el) return;
        el.className = 'd-none mb-3';
        el.textContent = '';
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

    function computeInitials(fullName) {
        const parts = String(fullName || '').trim().split(/\s+/).filter(Boolean).slice(0, 2);
        const initials = parts.map((p) => p.charAt(0).toUpperCase()).join('');
        return initials || 'FS';
    }

    function formatShortDateTime(raw) {
        if (!raw) return '';
        const normalized = String(raw).replace(' ', 'T');
        const dt = new Date(normalized);
        if (Number.isNaN(dt.getTime())) {
            return String(raw);
        }
        const months = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
        const mon = months[dt.getMonth()];
        const day = String(dt.getDate()).padStart(2, '0');
        const hrs = String(dt.getHours()).padStart(2, '0');
        const min = String(dt.getMinutes()).padStart(2, '0');
        return `${mon} ${day}, ${hrs}:${min}`;
    }

    function initStep52() {
        const API = global.FinSmartAPI;
        if (!API || typeof document === 'undefined') {
            return;
        }

        // Reveal progressive "Mark Read" buttons on unread support notifications
        document.querySelectorAll('.btn-mark-notif-read').forEach((btn) => {
            btn.classList.remove('d-none');
        });

        // -------------------------------------------------------------------
        // 1. Notifications (Header Dropdown + Support Notifications Feed)
        // -------------------------------------------------------------------
        const badgeEl = document.getElementById('headerNotificationBadge');
        const pillEl = document.getElementById('headerNotificationUnreadPill');
        const headerListEl = document.getElementById('headerNotificationList');
        const bellBtnEl = document.getElementById('headerNotificationBellBtn');
        const supportNotifContainer = document.getElementById('supportNotificationsContainer');
        const markAllForm = document.getElementById('markAllNotificationsForm');
        const notifFeedbackEl = document.getElementById('notificationsApiFeedback');
        const markingNotifIds = new Set();

        function updateUnreadIndicators(unreadCount) {
            const count = Math.max(0, Number(unreadCount) || 0);
            if (badgeEl) {
                badgeEl.textContent = count > 9 ? '9+' : String(count);
                badgeEl.classList.toggle('d-none', count <= 0);
            }
            if (pillEl) {
                pillEl.textContent = `${count} unread`;
            }
        }

        function renderHeaderNotifications(items) {
            if (!headerListEl) return;
            const unreadItems = (items || []).filter((n) => !n.is_read).slice(0, 5);
            if (unreadItems.length === 0) {
                const empty = document.createElement('div');
                empty.className = 'p-4 text-center text-muted small';
                empty.textContent = 'No notifications yet.';
                headerListEl.replaceChildren(empty);
                return;
            }

            const nodes = unreadItems.map((n) => {
                const item = document.createElement('div');
                item.className = 'list-group-item px-3 py-2 bg-light';
                item.dataset.notificationId = String(n.id);
                item.dataset.isRead = '0';
                item.setAttribute('role', 'button');
                item.setAttribute('title', 'Click to mark as read');

                const topRow = document.createElement('div');
                topRow.className = 'd-flex justify-content-between align-items-start gap-2';

                const titleEl = document.createElement('strong');
                titleEl.className = 'small text-dark';
                titleEl.textContent = n.title || '';

                const dotEl = document.createElement('span');
                dotEl.className = 'badge bg-primary rounded-circle p-1 notif-unread-dot';

                topRow.append(titleEl, dotEl);

                const msgEl = document.createElement('div');
                msgEl.className = 'text-muted small mt-1';
                msgEl.style.fontSize = '0.78rem';
                msgEl.textContent = n.message || '';

                const timeEl = document.createElement('div');
                timeEl.className = 'text-muted mt-1';
                timeEl.style.fontSize = '0.7rem';
                timeEl.textContent = formatShortDateTime(n.created_at);

                item.append(topRow, msgEl, timeEl);
                return item;
            });

            headerListEl.replaceChildren(...nodes);
        }

        function renderSupportNotifications(items) {
            if (!supportNotifContainer) return;
            const list = items || [];
            if (list.length === 0) {
                const empty = document.createElement('p');
                empty.className = 'text-muted small mb-0';
                empty.textContent = 'No notifications yet.';
                supportNotifContainer.replaceChildren(empty);
                return;
            }

            const wrapper = document.createElement('div');
            wrapper.className = 'list-group list-group-flush';
            wrapper.id = 'supportNotificationsList';

            list.forEach((n) => {
                const row = document.createElement('div');
                row.className = 'list-group-item px-0 py-3 d-flex justify-content-between align-items-start gap-3';
                row.dataset.notificationId = String(n.id);
                row.dataset.isRead = n.is_read ? '1' : '0';

                const left = document.createElement('div');
                const titleLine = document.createElement('div');
                titleLine.className = 'fw-semibold small text-dark';
                if (!n.is_read) {
                    const newBadge = document.createElement('span');
                    newBadge.className = 'badge bg-primary me-1 notif-new-badge';
                    newBadge.textContent = 'New';
                    titleLine.appendChild(newBadge);
                }
                titleLine.appendChild(document.createTextNode(n.title || ''));

                const msg = document.createElement('div');
                msg.className = 'text-muted small mt-1';
                msg.textContent = n.message || '';

                left.append(titleLine, msg);

                const right = document.createElement('div');
                right.className = 'd-flex align-items-center gap-2 text-nowrap';
                if (!n.is_read) {
                    const markBtn = document.createElement('button');
                    markBtn.type = 'button';
                    markBtn.className = 'btn btn-sm btn-outline-secondary rounded-pill px-2 py-0 btn-mark-notif-read';
                    markBtn.dataset.notificationId = String(n.id);
                    markBtn.textContent = 'Mark Read';
                    right.appendChild(markBtn);
                }

                const timeSpan = document.createElement('span');
                timeSpan.className = 'text-muted small';
                timeSpan.textContent = formatShortDateTime(n.created_at);
                right.appendChild(timeSpan);

                row.append(left, right);
                wrapper.appendChild(row);
            });

            supportNotifContainer.replaceChildren(wrapper);
        }

        async function refreshNotifications() {
            try {
                const limit = supportNotifContainer ? 25 : 5;
                const data = await API.notifications.list({ limit });
                updateUnreadIndicators(data.unread_count);
                renderHeaderNotifications(data.notifications);
                if (supportNotifContainer) {
                    renderSupportNotifications(data.notifications);
                }
            } catch (_) {
                // Keep initial server-rendered notifications intact on transient errors
            }
        }

        async function handleMarkSingleRead(notifId) {
            const id = Number(notifId);
            if (!id || markingNotifIds.has(id)) {
                return;
            }
            markingNotifIds.add(id);
            clearFeedback(notifFeedbackEl);

            try {
                await API.notifications.markRead(id);
                await refreshNotifications();
            } catch (err) {
                showFeedback(notifFeedbackEl, 'danger', err.message || 'Unable to mark notification as read.');
            } finally {
                markingNotifIds.delete(id);
            }
        }

        if (headerListEl) {
            headerListEl.addEventListener('click', (e) => {
                const item = e.target.closest('[data-notification-id][data-is-read="0"]');
                if (!item) return;
                e.stopPropagation();
                handleMarkSingleRead(item.dataset.notificationId);
            });
        }

        if (bellBtnEl) {
            const dropdownRoot = bellBtnEl.closest('.dropdown');
            if (dropdownRoot) {
                dropdownRoot.addEventListener('show.bs.dropdown', () => {
                    refreshNotifications();
                });
            }
        }

        if (supportNotifContainer) {
            supportNotifContainer.addEventListener('click', (e) => {
                const btn = e.target.closest('.btn-mark-notif-read');
                if (!btn) return;
                btn.disabled = true;
                handleMarkSingleRead(btn.dataset.notificationId);
            });
        }

        if (markAllForm) {
            markAllForm.addEventListener('submit', async (e) => {
                e.preventDefault();
                if (markAllForm.dataset.submitting === '1') return;

                clearFeedback(notifFeedbackEl);
                setFormBusy(markAllForm, true, 'Updating...');
                try {
                    await API.notifications.markAllRead();
                    await refreshNotifications();
                    showFeedback(notifFeedbackEl, 'info', 'All notifications marked as read.');
                } catch (err) {
                    showFeedback(notifFeedbackEl, 'danger', err.message || 'Unable to mark notifications as read.');
                } finally {
                    setFormBusy(markAllForm, false);
                }
            });
        }

        // -------------------------------------------------------------------
        // 2. Customer Profile KYC Update (PUT /api/v1/profile.php)
        //    Note: Change Password form remains on native PHP POST.
        // -------------------------------------------------------------------
        const profileForm = document.getElementById('profileUpdateForm');
        const profileFeedbackEl = document.getElementById('profileApiFeedback');

        if (profileForm) {
            profileForm.addEventListener('submit', async (e) => {
                e.preventDefault();
                if (profileForm.dataset.submitting === '1') return;

                clearFeedback(profileFeedbackEl);
                const formData = new FormData(profileForm);
                const dobRaw = String(formData.get('date_of_birth') || '').trim();
                const payload = {
                    full_name: String(formData.get('full_name') || '').trim(),
                    phone: String(formData.get('phone') || '').trim(),
                    address: String(formData.get('address') || '').trim(),
                    date_of_birth: dobRaw !== '' ? dobRaw : null,
                    national_id: String(formData.get('national_id') || '').trim(),
                };

                setFormBusy(profileForm, true, 'Saving...');
                try {
                    const data = await API.profile.update(payload);
                    const updated = data && data.profile ? data.profile : null;
                    if (updated) {
                        const headerName = document.getElementById('headerUserName');
                        const headerAvatar = document.getElementById('headerUserAvatar');
                        if (headerName) headerName.textContent = updated.full_name;
                        if (headerAvatar) headerAvatar.textContent = computeInitials(updated.full_name);
                    }
                    showFeedback(profileFeedbackEl, 'success', 'Profile information updated.');
                } catch (err) {
                    showFeedback(profileFeedbackEl, 'danger', err.message || 'Unable to update profile.');
                } finally {
                    setFormBusy(profileForm, false);
                }
            });
        }

        // -------------------------------------------------------------------
        // 3. Support Tickets Creation (POST /api/v1/support.php)
        // -------------------------------------------------------------------
        const ticketForm = document.getElementById('supportTicketForm');
        const ticketFeedbackEl = document.getElementById('supportTicketFeedback');
        const ticketsContainer = document.getElementById('supportTicketsContainer');

        function appendTicketCard(ticket) {
            if (!ticketsContainer || !ticket) return;

            let listEl = document.getElementById('supportTicketsList');
            const emptyEl = document.getElementById('supportTicketsEmpty');
            if (!listEl) {
                listEl = document.createElement('div');
                listEl.className = 'd-grid gap-3';
                listEl.id = 'supportTicketsList';
                if (emptyEl) {
                    ticketsContainer.replaceChildren(listEl);
                } else {
                    ticketsContainer.appendChild(listEl);
                }
            }

            const card = document.createElement('div');
            card.className = 'p-3 rounded-4 border bg-light';
            card.dataset.ticketId = String(ticket.id);

            const header = document.createElement('div');
            header.className = 'd-flex justify-content-between align-items-start gap-2 mb-2';

            const left = document.createElement('div');
            const catBadge = document.createElement('span');
            catBadge.className = 'badge bg-secondary-subtle text-secondary text-uppercase me-1';
            catBadge.textContent = ticket.category || 'general';

            const subj = document.createElement('strong');
            subj.className = 'text-dark';
            subj.textContent = ticket.subject || '';

            left.append(catBadge, subj);

            const statusSpan = document.createElement('span');
            statusSpan.className = 'badge rounded-pill px-2 py-1 fw-medium bg-warning-subtle text-warning-emphasis border border-warning-subtle';
            statusSpan.textContent = 'Open';

            header.append(left, statusSpan);

            const msg = document.createElement('p');
            msg.className = 'small text-muted mb-2';
            msg.textContent = ticket.message || '';

            const opened = document.createElement('div');
            opened.className = 'text-muted mt-2';
            opened.style.fontSize = '0.72rem';
            opened.textContent = `Opened ${formatShortDateTime(ticket.created_at)}`;

            card.append(header, msg, opened);
            listEl.prepend(card);
        }

        if (ticketForm) {
            ticketForm.addEventListener('submit', async (e) => {
                e.preventDefault();
                if (ticketForm.dataset.submitting === '1') return;

                clearFeedback(ticketFeedbackEl);
                const formData = new FormData(ticketForm);
                const payload = {
                    category: String(formData.get('category') || 'general').trim(),
                    subject: String(formData.get('subject') || '').trim(),
                    message: String(formData.get('message') || '').trim(),
                };

                setFormBusy(ticketForm, true, 'Submitting...');
                try {
                    const data = await API.support.create(payload);
                    if (data && data.ticket) {
                        appendTicketCard(data.ticket);
                    }
                    ticketForm.reset();
                    showFeedback(ticketFeedbackEl, 'success', 'Support ticket submitted. Our team will respond shortly.');
                } catch (err) {
                    showFeedback(ticketFeedbackEl, 'danger', err.message || 'Unable to submit support ticket.');
                } finally {
                    setFormBusy(ticketForm, false);
                }
            });
        }
    }

    if (typeof document !== 'undefined') {
        document.addEventListener('DOMContentLoaded', initStep52);
    }
})(typeof window !== 'undefined' ? window : globalThis);
