/* Smartway Practitioner Manager: admin behaviour. Vanilla ES5, no globals. The server is the real guard
 * (nonces, capability, atomic status transitions); this only adds confirmations, panels and
 * double-submit protection. */
(function () {
	'use strict';

	var doc = document;
	var lastSubmitter = null;

	function matches(el, selector) {
		if (!el || el.nodeType !== 1) {
			return false;
		}
		var fn = el.matches || el.msMatchesSelector || el.webkitMatchesSelector;
		return fn ? fn.call(el, selector) : false;
	}

	function closest(el, selector) {
		while (el && el.nodeType === 1) {
			if (matches(el, selector)) {
				return el;
			}
			el = el.parentNode;
		}
		return null;
	}

	function each(list, fn) {
		for (var i = 0; i < list.length; i++) {
			fn(list[i], i);
		}
	}

	/* ---------- Which button submitted a form (also buttons linked with the form attribute) ---------- */
	doc.addEventListener('click', function (e) {
		var btn = closest(e.target, 'button, input[type="submit"]');
		if (btn && (btn.type === 'submit' || btn.getAttribute('type') === 'submit')) {
			lastSubmitter = btn;
		}
	}, true);

	function submitterOf(form, e) {
		if (e && e.submitter) {
			return e.submitter;
		}
		if (lastSubmitter && lastSubmitter.form === form) {
			return lastSubmitter;
		}
		return null;
	}

	/* ---------- Bulk actions: confirmation with the number of selected rows ---------- */
	function bulkAllowed(form, submitter) {
		if (!submitter || !/^spm_doaction2?$/.test(submitter.name || '')) {
			return true;
		}
		var suffix = submitter.name === 'spm_doaction2' ? '2' : '';
		var select = form.querySelector('select[name="spm_bulk_action' + suffix + '"]');
		if (!select || !select.value) {
			return true;
		}
		var count = form.querySelectorAll('input[name="ids[]"]:checked').length;
		if (!count) {
			window.alert(form.getAttribute('data-spm-none') || 'Select at least one application first.');
			return false;
		}
		var option = select.options[select.selectedIndex];
		var message = option ? option.getAttribute('data-confirm') : '';
		if (!message) {
			return true;
		}
		return window.confirm(message.replace('%d', String(count)));
	}

	/* ---------- Confirmations and double-submit protection ---------- */
	function setBusy(form, busy) {
		if (busy) {
			form.setAttribute('data-spm-busy', '1');
		} else {
			form.removeAttribute('data-spm-busy');
		}
		each(form.elements, function (el) {
			if (el.type === 'submit') {
				el.disabled = busy;
				if (el.classList) {
					el.classList[busy ? 'add' : 'remove']('disabled');
				}
			}
		});
	}

	doc.addEventListener('submit', function (e) {
		var form = e.target;
		if (e.defaultPrevented || !matches(form, 'form.spm-form, form[data-spm-list]')) {
			return;
		}
		if (form.getAttribute('data-spm-busy') === '1') {
			e.preventDefault();
			return;
		}
		var submitter = submitterOf(form, e);
		var message = form.getAttribute('data-spm-confirm');
		if (message && !window.confirm(message)) {
			e.preventDefault();
			return;
		}
		if (form.hasAttribute('data-spm-list') && !bulkAllowed(form, submitter)) {
			e.preventDefault();
			return;
		}
		form.setAttribute('data-spm-busy', '1');
		// Disable after the browser has collected the form data, so the clicked button's name is still sent.
		window.setTimeout(function () {
			setBusy(form, true);
		}, 0);
	}, false);

	// Back/forward cache: make the forms usable again.
	window.addEventListener('pageshow', function (e) {
		if (e.persisted) {
			each(doc.querySelectorAll('form[data-spm-busy]'), function (form) {
				setBusy(form, false);
			});
		}
	});

	/* ---------- Decline / revoke panels ---------- */
	function setPanel(id, open, focus) {
		var panel = doc.getElementById(id);
		if (!panel) {
			return;
		}
		panel.hidden = !open;
		each(doc.querySelectorAll('[data-spm-toggle="' + id + '"][aria-controls]'), function (toggle) {
			toggle.setAttribute('aria-expanded', open ? 'true' : 'false');
		});
		if (open && focus) {
			var field = panel.querySelector('textarea, input[type="text"], input[type="checkbox"]');
			if (field) {
				field.focus();
			}
		}
		if (!open && focus) {
			var opener = doc.querySelector('[data-spm-toggle="' + id + '"][aria-controls]');
			if (opener) {
				opener.focus();
			}
		}
	}

	doc.addEventListener('click', function (e) {
		var toggle = closest(e.target, '[data-spm-toggle]');
		if (!toggle) {
			return;
		}
		e.preventDefault();
		var id = toggle.getAttribute('data-spm-toggle');
		var panel = doc.getElementById(id);
		if (panel) {
			setPanel(id, panel.hidden, true);
		}
	});

	function openFromHash() {
		var id = (window.location.hash || '').replace(/^#/, '');
		if (/^spm-(decline|revoke)$/.test(id) && doc.getElementById(id)) {
			setPanel(id, true, true);
			if (doc.getElementById(id).scrollIntoView) {
				doc.getElementById(id).scrollIntoView({ block: 'center' });
			}
		}
	}

	/* ---------- "Email applicants" only matters for bulk Decline ---------- */
	function syncNotify(select) {
		each(doc.querySelectorAll('[data-spm-notify-for="' + select.name + '"]'), function (label) {
			label.hidden = select.value !== 'decline';
		});
	}

	doc.addEventListener('change', function (e) {
		if (matches(e.target, 'select.spm-bulk-select')) {
			syncNotify(e.target);
		}
	});

	/* ---------- Email preview frames: grow to the email's height ---------- */
	function fitFrame(frame) {
		try {
			var d = frame.contentDocument;
			if (d && d.documentElement) {
				var h = Math.max(d.documentElement.scrollHeight, d.body ? d.body.scrollHeight : 0);
				if (h > 200) {
					frame.style.height = Math.min(h + 4, 4000) + 'px';
				}
			}
		} catch (err) {
			// Cross-origin or not ready: keep the CSS height.
		}
	}

	/* ---------- Read-only link box: select on focus ---------- */
	doc.addEventListener('focusin', function (e) {
		if (matches(e.target, 'input[data-spm-select]')) {
			e.target.select();
		}
	});

	function ready() {
		each(doc.querySelectorAll('select.spm-bulk-select'), syncNotify);
		each(doc.querySelectorAll('iframe[data-spm-preview]'), function (frame) {
			frame.addEventListener('load', function () {
				fitFrame(frame);
			});
			if (frame.contentDocument && frame.contentDocument.readyState === 'complete') {
				fitFrame(frame);
			}
		});
		openFromHash();
	}

	window.addEventListener('hashchange', openFromHash);

	if (doc.readyState === 'loading') {
		doc.addEventListener('DOMContentLoaded', ready);
	} else {
		ready();
	}
}());
