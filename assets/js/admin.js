(function () {
	'use strict';

	const UI = window.LVCF7_UI || { ajaxUrl: '', nonce: '', detailUrl: '', statuses: {}, siteName: '', templates: {} };
	let activeLeadId = 0;
	let activeLead = null;

	function toast(msg, isError) {
		let el = document.querySelector('.lv-toast');
		if (!el) {
			el = document.createElement('div');
			el.className = 'lv-toast';
			document.body.appendChild(el);
		}
		el.textContent = msg;
		el.classList.toggle('is-error', !!isError);
		el.classList.add('is-visible');
		clearTimeout(el._t);
		el._t = setTimeout(() => el.classList.remove('is-visible'), 2600);
	}

	function postAjax(data) {
		const fd = new FormData();
		fd.append('nonce', UI.nonce);
		Object.keys(data).forEach(k => fd.append(k, data[k]));
		return fetch(UI.ajaxUrl, { method: 'POST', credentials: 'same-origin', body: fd }).then(r => r.json());
	}

	function esc(s) {
		return String(s ?? '').replace(/[&<>"']/g, m => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[m]));
	}

	function fillTemplate(tplKey) {
		const tpl = (UI.templates || {})[tplKey];
		if (!tpl || !activeLead) return;
		const name = activeLead.contact_name ? activeLead.contact_name.split(' ')[0] : 'there';
		const subj = activeLead.contact_subject || activeLead.form_title || 'Your inquiry';
		const site = UI.siteName || 'Our Team';
		const swap = s => String(s).replace(/\{name\}/g, name).replace(/\{subject\}/g, subj).replace(/\{site\}/g, site);
		drawer.querySelector('.lv-reply-subject').value = swap(tpl.subject);
		drawer.querySelector('.lv-reply-body').value = swap(tpl.body);
		updateMailtoLink();
	}

	function updateMailtoLink() {
		const a = drawer && drawer.querySelector('.lv-drawer-mailto');
		if (!a || !activeLead || !activeLead.contact_email) return;
		const subj = drawer.querySelector('.lv-reply-subject').value || '';
		const body = drawer.querySelector('.lv-reply-body').value || '';
		a.href = 'mailto:' + encodeURIComponent(activeLead.contact_email) + '?subject=' + encodeURIComponent(subj) + '&body=' + encodeURIComponent(body);
	}

	const drawer = document.querySelector('.lv-drawer');
	const backdrop = document.querySelector('.lv-drawer-backdrop');

	function closeDrawer() {
		if (!drawer) return;
		drawer.hidden = true;
		if (backdrop) backdrop.hidden = true;
		activeLeadId = 0;
		activeLead = null;
	}

	function openDrawer(leadId) {
		if (!drawer || !leadId) return;
		activeLeadId = Number(leadId);
		drawer.hidden = false;
		if (backdrop) backdrop.hidden = false;
		drawer.querySelector('.lv-drawer-name').textContent = 'Loading…';
		drawer.querySelector('.lv-drawer-email').textContent = '';
		drawer.querySelector('.lv-drawer-fields').innerHTML = '<p class="lv-muted">Fetching inquiry…</p>';

		postAjax({ action: 'lvcf7_get_lead', lead_id: leadId }).then(res => {
			if (!res.success) {
				drawer.querySelector('.lv-drawer-fields').innerHTML = '<p class="lv-muted">Could not load inquiry.</p>';
				return;
			}
			const lead = res.data;
			activeLead = lead;

			const av = drawer.querySelector('.lv-drawer-avatar');
			av.textContent = lead.initials || '?';
			av.style.background = lead.avatar_color || '#0f766e';
			drawer.querySelector('.lv-drawer-name').textContent = lead.contact_name || lead.contact_email || ('Inquiry #' + lead.id);
			drawer.querySelector('.lv-drawer-email').textContent = [lead.contact_email, lead.reference_id, lead.relative_time].filter(Boolean).join(' · ');

			const scoreEl = drawer.querySelector('.lv-drawer-score');
			if (scoreEl) {
				const s = Number(lead.lead_score || 0);
				const cls = s >= 75 ? 'is-high' : (s >= 45 ? 'is-mid' : 'is-low');
				const lbl = s >= 75 ? 'Hot' : (s >= 45 ? 'Good' : 'Low');
				scoreEl.className = `lv-drawer-score lv-score ${cls}`;
				scoreEl.textContent = `${s} · ${lbl}`;
			}

			const doneBtn = drawer.querySelector('.lv-drawer-mark-replied');
			if (doneBtn) {
				doneBtn.classList.toggle('is-done', !!lead.replied_at);
				doneBtn.textContent = lead.replied_at ? 'Replied ✓' : 'Mark Replied ✓';
			}

			const sel = drawer.querySelector('.lv-drawer-status');
			sel.innerHTML = Object.entries(UI.statuses || {}).map(([k, lbl]) => `<option value="${esc(k)}"${k === lead.status ? ' selected' : ''}>${esc(lbl)}</option>`).join('');
			sel.dataset.leadId = lead.id;

			const resend = drawer.querySelector('.lv-drawer-resend');
			resend.hidden = lead.mail_status !== 'failed';
			resend.disabled = false;
			resend.dataset.leadId = lead.id;

			drawer.querySelector('.lv-drawer-fu-state').textContent = lead.follow_up_ymd ? 'Due ' + lead.follow_up_ymd : '';
			drawer.querySelectorAll('.lv-tpl-btn').forEach(b => b.classList.remove('is-active'));

			const fields = lead.fields || {};
			const entries = Object.keys(fields).filter(k => {
				const v = fields[k];
				return v !== '' && v !== null && !(Array.isArray(v) && !v.length);
			}).map(k => {
				const label = k.replace(/[-_]+/g, ' ');
				const val = Array.isArray(fields[k]) ? fields[k].join(', ') : String(fields[k]);
				const isWide = val.length > 52 || /message|summary|brief|notes|detail/i.test(k);
				return `<div class="lv-drawer-field${isWide ? ' is-wide' : ''}"><strong>${esc(label)}</strong><div>${esc(val)}</div></div>`;
			}).join('');
			drawer.querySelector('.lv-drawer-fields').innerHTML = entries || '<p class="lv-muted">No fields recorded.</p>';

			drawer.querySelector('#lv-drawer-notes').value = lead.notes || '';
			drawer.querySelector('.lv-reply-subject').value = 'Re: ' + (lead.contact_subject || 'Your inquiry');
			drawer.querySelector('.lv-reply-body').value = '';
			drawer.querySelector('.lv-drawer-full-link').href = UI.detailUrl + lead.id;
			updateMailtoLink();

			const row = document.querySelector(`.lv-row[data-lead-id="${lead.id}"]`);
			if (row) {
				row.classList.remove('is-unread');
				const dot = row.querySelector('.lv-unread-dot');
				if (dot) dot.remove();
			}
		}).catch(() => toast('Could not load inquiry.', true));
	}

	document.addEventListener('click', e => {
		const openBtn = e.target.closest('.lv-open-drawer');
		if (openBtn) { openDrawer(openBtn.getAttribute('data-lead-id')); return; }
		if (e.target.closest('.lv-drawer-close') || e.target === backdrop) { closeDrawer(); return; }

		if (e.target.closest('.lv-drawer-copy-email')) {
			if (activeLead && activeLead.contact_email && navigator.clipboard) {
				navigator.clipboard.writeText(activeLead.contact_email).then(() => toast('Email copied!'));
			}
			return;
		}
		const tplBtn = e.target.closest('.lv-tpl-btn');
		if (tplBtn) {
			drawer.querySelectorAll('.lv-tpl-btn').forEach(b => b.classList.remove('is-active'));
			tplBtn.classList.add('is-active');
			fillTemplate(tplBtn.getAttribute('data-tpl'));
			return;
		}

		const sendBtn = e.target.closest('.lv-send-reply-btn');
		if (sendBtn && activeLeadId) {
			const subject = drawer.querySelector('.lv-reply-subject').value;
			const body = drawer.querySelector('.lv-reply-body').value;
			sendBtn.disabled = true;
			sendBtn.textContent = 'Sending…';
			postAjax({ action: 'lvcf7_send_reply', lead_id: activeLeadId, subject, body }).then(res => {
				sendBtn.disabled = false;
				sendBtn.textContent = 'Send Reply Now';
				if (res.success) {
					toast(res.data.message || 'Reply sent!');
					drawer.querySelector('.lv-reply-body').value = '';
					const fuRow = document.querySelector(`.lv-fu-row[data-lead-id="${activeLeadId}"]`);
					if (fuRow) fuRow.remove();
				} else {
					toast((res.data && res.data.message) || 'Reply failed.', true);
				}
			}).catch(() => { sendBtn.disabled = false; sendBtn.textContent = 'Send Reply Now'; toast('Request failed.', true); });
			return;
		}

		const snoozeBtn = e.target.closest('.lv-snooze-btn, .lv-drawer-snooze');
		if (snoozeBtn) {
			const id = snoozeBtn.getAttribute('data-lead-id') || activeLeadId;
			const preset = snoozeBtn.getAttribute('data-preset');
			postAjax({ action: 'lvcf7_set_followup', lead_id: id, preset }).then(res => {
				if (res.success) {
					toast(preset === 'clear' ? 'Reminder cleared.' : 'Reminder set for ' + res.data.label);
					const st = drawer && drawer.querySelector('.lv-drawer-fu-state');
					if (st && Number(id) === activeLeadId) st.textContent = res.data.follow_up_at ? 'Due ' + res.data.follow_up_at.slice(0, 10) : '';
					if (snoozeBtn.classList.contains('lv-snooze-btn')) {
						const row = snoozeBtn.closest('.lv-fu-row');
						if (row) row.remove();
					}
				}
			});
			return;
		}

		const doneBtn = e.target.closest('.lv-mark-replied-btn, .lv-drawer-mark-replied');
		if (doneBtn) {
			const id = doneBtn.getAttribute('data-lead-id') || activeLeadId;
			postAjax({ action: 'lvcf7_mark_replied', lead_id: id }).then(res => {
				if (res.success) {
					toast('Marked as Replied!');
					const drDone = drawer && drawer.querySelector('.lv-drawer-mark-replied');
					if (drDone && Number(id) === activeLeadId) {
						drDone.classList.add('is-done');
						drDone.textContent = 'Replied ✓';
					}
					const fuRow = document.querySelector(`.lv-fu-row[data-lead-id="${id}"]`);
					if (fuRow) fuRow.remove();
				}
			});
			return;
		}

		if (e.target.closest('.lv-drawer-save-note') && activeLeadId) {
			const notes = drawer.querySelector('#lv-drawer-notes').value;
			postAjax({ action: 'lvcf7_save_note', lead_id: activeLeadId, notes }).then(res => {
				if (res.success) toast('Note saved!');
				else toast('Could not save note.', true);
			});
			return;
		}

		const del = e.target.closest('.lvcf7-confirm-delete');
		if (del && !window.confirm('Permanently delete this inquiry and its attachments?')) {
			e.preventDefault();
			return;
		}

		const resend = e.target.closest('.lvcf7-ajax-resend, .lv-drawer-resend');
		if (resend) {
			const id = resend.getAttribute('data-lead-id') || activeLeadId;
			resend.disabled = true;
			postAjax({ action: 'lvcf7_resend_mail', lead_id: id }).then(res => {
				if (res.success) { toast('Email sent!'); resend.hidden = true; }
				else { toast((res.data && res.data.error) || 'Could not send email.', true); resend.disabled = false; }
			});
			return;
		}

		const testWh = e.target.closest('.lv-test-webhook');
		if (testWh) {
			const url = document.getElementById('lv-wh-url')?.value || '';
			testWh.disabled = true; testWh.textContent = 'Sending…';
			postAjax({ action: 'lvcf7_test_webhook', webhook_url: url }).then(res => {
				testWh.disabled = false; testWh.textContent = 'Send Test Alert';
				toast((res.data && res.data.message) || (res.success ? 'Connected!' : 'Alert failed.'), !res.success);
			}).catch(() => { testWh.disabled = false; testWh.textContent = 'Send Test Alert'; toast('Request failed.', true); });
		}
	});

	if (drawer) {
		drawer.querySelector('.lv-reply-subject').addEventListener('input', updateMailtoLink);
		drawer.querySelector('.lv-reply-body').addEventListener('input', updateMailtoLink);
	}
	document.addEventListener('keydown', e => { if (e.key === 'Escape') closeDrawer(); });

	document.addEventListener('change', e => {
		const sel = e.target.closest('.lvcf7-inline-status, .lv-drawer-status');
		if (!sel) return;
		const id = sel.getAttribute('data-lead-id') || activeLeadId;
		postAjax({ action: 'lvcf7_update_status', lead_id: id, status: sel.value }).then(res => {
			if (res.success) toast('Updated to ' + res.data.label);
			else toast('Could not update status.', true);
		});
	});

	const checkAll = document.querySelector('.lvcf7-check-all');
	const selBadge = document.querySelector('.lv-selected-count');
	function refreshSelectedCount() {
		const n = document.querySelectorAll('input[name="lead_ids[]"]:checked').length;
		if (selBadge) {
			selBadge.hidden = n === 0;
			selBadge.textContent = n + ' selected';
		}
	}
	if (checkAll) {
		checkAll.addEventListener('change', () => {
			document.querySelectorAll('input[name="lead_ids[]"]').forEach(cb => { cb.checked = checkAll.checked; });
			refreshSelectedCount();
		});
	}
	document.addEventListener('change', e => {
		if (e.target.matches('input[name="lead_ids[]"]')) refreshSelectedCount();
	});

	const wrap = document.querySelector('.lv-wrap');
	const autoId = wrap ? Number(wrap.getAttribute('data-auto-preview') || 0) : 0;
	if (autoId > 0) openDrawer(autoId);
})();
