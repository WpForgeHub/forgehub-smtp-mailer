(function () {
	'use strict';

	if (typeof wpfhSmtpAdmin === 'undefined') {
		return;
	}

	function postAjax(action, data) {
		var body = new URLSearchParams();
		body.append('action', action);
		body.append('nonce', wpfhSmtpAdmin.nonce);
		Object.keys(data || {}).forEach(function (key) {
			body.append(key, data[key]);
		});

		return fetch(wpfhSmtpAdmin.ajaxUrl, {
			method: 'POST',
			credentials: 'same-origin',
			headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
			body: body.toString()
		}).then(function (resp) {
			return resp.json();
		});
	}

	function setResultBox(el, state, text) {
		if (!el) {
			return;
		}
		el.hidden = false;
		el.className = 'wpfh-inline-result is-' + state;
		el.textContent = text;
	}

	// 1. Provider Presets
	var presetButtons = document.querySelectorAll('.wpfh-preset-btn');
	var presetInput = document.getElementById('wpfh_smtp_preset');
	var hostInput = document.getElementById('wpfh_smtp_host');
	var portInput = document.getElementById('wpfh_smtp_port');
	var encSelect = document.getElementById('wpfh_smtp_encryption');

	presetButtons.forEach(function (btn) {
		btn.addEventListener('click', function () {
			var key = btn.getAttribute('data-preset');
			var preset = wpfhSmtpAdmin.presets && wpfhSmtpAdmin.presets[key];
			presetButtons.forEach(function (b) {
				b.classList.remove('is-active');
			});
			btn.classList.add('is-active');
			if (presetInput) {
				presetInput.value = key;
			}
			if (preset && key !== 'custom') {
				if (hostInput && preset.host) {
					hostInput.value = preset.host;
				}
				if (portInput && preset.port) {
					portInput.value = String(preset.port);
				}
				if (encSelect && preset.encryption) {
					encSelect.value = preset.encryption;
				}
			}
		});
	});

	// 2. Toggle Auth fields visibility
	var authCheck = document.getElementById('wpfh_smtp_auth');
	var authFields = document.getElementById('wpfh-smtp-auth-fields');
	function syncAuthVisibility() {
		if (!authCheck || !authFields) {
			return;
		}
		authFields.style.opacity = authCheck.checked ? '1' : '0.55';
	}
	if (authCheck) {
		authCheck.addEventListener('change', syncAuthVisibility);
		syncAuthVisibility();
	}

	// 3. Test Connection AJAX
	var testConnBtn = document.getElementById('wpfh-smtp-test-conn-btn');
	var connResult = document.getElementById('wpfh-smtp-conn-result');
	if (testConnBtn) {
		testConnBtn.addEventListener('click', function () {
			testConnBtn.disabled = true;
			setResultBox(connResult, 'loading', wpfhSmtpAdmin.i18n.testing);
			postAjax('wpfh_smtp_test_connection', {
				host: hostInput ? hostInput.value.trim() : '',
				port: portInput ? portInput.value : '587',
				encryption: encSelect ? encSelect.value : 'tls'
			})
				.then(function (json) {
					if (json && json.success && json.data) {
						var msg = 'Connected in ' + json.data.latency + 'ms';
						if (json.data.banner) {
							msg += ' — ' + json.data.banner;
						}
						setResultBox(connResult, 'success', msg);
					} else {
						var err = (json && json.data && (json.data.error || json.data.message)) || wpfhSmtpAdmin.i18n.networkError;
						setResultBox(connResult, 'error', err);
					}
				})
				.catch(function () {
					setResultBox(connResult, 'error', wpfhSmtpAdmin.i18n.networkError);
				})
				.finally(function () {
					testConnBtn.disabled = false;
				});
		});
	}

	// 4. Send Test Email AJAX
	var sendTestBtn = document.getElementById('wpfh-smtp-send-test-btn');
	var testResult = document.getElementById('wpfh-smtp-test-result');
	if (sendTestBtn) {
		sendTestBtn.addEventListener('click', function () {
			var toEl = document.getElementById('wpfh_test_to');
			var subjEl = document.getElementById('wpfh_test_subject');
			var bodyEl = document.getElementById('wpfh_test_body');
			var htmlEl = document.getElementById('wpfh_test_html');

			sendTestBtn.disabled = true;
			setResultBox(testResult, 'loading', wpfhSmtpAdmin.i18n.sending);

			postAjax('wpfh_smtp_send_test_email', {
				to: toEl ? toEl.value.trim() : '',
				subject: subjEl ? subjEl.value : '',
				body: bodyEl ? bodyEl.value : '',
				as_html: htmlEl && htmlEl.checked ? '1' : '0'
			})
				.then(function (json) {
					if (json && json.success && json.data) {
						setResultBox(testResult, 'success', json.data.message || 'Test email sent.');
					} else {
						var err = (json && json.data && json.data.message) || wpfhSmtpAdmin.i18n.networkError;
						setResultBox(testResult, 'error', err);
					}
				})
				.catch(function () {
					setResultBox(testResult, 'error', wpfhSmtpAdmin.i18n.networkError);
				})
				.finally(function () {
					sendTestBtn.disabled = false;
				});
		});
	}

	// 5. Pro Email Log Actions (Resend, Delete, Clear)
	var logResult = document.getElementById('wpfh-smtp-log-result');

	document.querySelectorAll('.wpfh-resend-btn').forEach(function (btn) {
		btn.addEventListener('click', function () {
			var id = btn.getAttribute('data-log-id');
			btn.disabled = true;
			setResultBox(logResult, 'loading', wpfhSmtpAdmin.i18n.resending);
			postAjax('wpfh_smtp_pro_resend', { log_id: id })
				.then(function (json) {
					if (json && json.success) {
						setResultBox(logResult, 'success', (json.data && json.data.message) || 'Email resent.');
					} else {
						setResultBox(logResult, 'error', (json && json.data && json.data.message) || wpfhSmtpAdmin.i18n.networkError);
					}
				})
				.catch(function () {
					setResultBox(logResult, 'error', wpfhSmtpAdmin.i18n.networkError);
				})
				.finally(function () {
					btn.disabled = false;
				});
		});
	});

	document.querySelectorAll('.wpfh-delete-log-btn').forEach(function (btn) {
		btn.addEventListener('click', function () {
			var id = btn.getAttribute('data-log-id');
			btn.disabled = true;
			postAjax('wpfh_smtp_pro_delete_log', { log_id: id })
				.then(function (json) {
					if (json && json.success) {
						var row = btn.closest('tr');
						if (row) {
							row.remove();
						}
					}
				})
				.finally(function () {
					btn.disabled = false;
				});
		});
	});

	var clearBtn = document.getElementById('wpfh-smtp-clear-logs-btn');
	if (clearBtn) {
		clearBtn.addEventListener('click', function () {
			if (!window.confirm(wpfhSmtpAdmin.i18n.confirmClear)) {
				return;
			}
			clearBtn.disabled = true;
			postAjax('wpfh_smtp_pro_clear_logs', {})
				.then(function (json) {
					if (json && json.success) {
						window.location.reload();
					}
				})
				.finally(function () {
					clearBtn.disabled = false;
				});
		});
	}
})();
