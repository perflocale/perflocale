/* global perflocaleJobs */
/**
 * PerfLocale - Background Jobs admin page.
 *
 *   1. Polls /wp-json/perflocale/v1/jobs every 5 seconds for the rows in
 *      'queued' or 'running' state (include[]) and updates them in place.
 *      Stops as soon as no row is in-flight; pauses in a hidden tab.
 *
 *   2. Wires per-row [data-perflocale-jobs-action] buttons (details,
 *      cancel) to the REST API; Retry and Delete are links to their
 *      confirm page. One delegated click handler at
 *      document level, so newly-rendered rows pick up the same wiring
 *      without re-binding.
 *
 * All dynamic data (REST URLs, REST nonce, translated labels) is passed
 * in via wp_localize_script() as window.perflocaleJobs.
 */

(function () {
	'use strict';

	if (typeof perflocaleJobs === 'undefined') {
		return;
	}

	var labels = perflocaleJobs.labels || {};
	var pollUrl = perflocaleJobs.pollUrl || '';
	var nonce = perflocaleJobs.nonce || '';
	var ago = perflocaleJobs.ago || '';
	var isMultisite = !!perflocaleJobs.isMultisite;
	var i18n = perflocaleJobs.i18n || {};
	var t = function (key, fallback) { return i18n[key] || fallback; };

	var escapeHtml = function (s) {
		return String(s).replace(/[&<>"']/g, function (c) {
			return ({
				'&': '&amp;',
				'<': '&lt;',
				'>': '&gt;',
				'"': '&quot;',
				"'": '&#39;'
			})[c];
		});
	};

	// Fill a translated format: %1$s, %2$s, ... from args, and %% as %.
	var format = function (fmt, args) {
		return String(fmt).replace(/%(?:(\d+)\$s|%)/g, function (m, n) {
			return n ? String(args[n - 1] === undefined ? '' : args[n - 1]) : '%';
		});
	};

	var formatNumber = function (n) {
		var num = Math.max(0, parseInt(n, 10) || 0);
		try {
			return num.toLocaleString(document.documentElement.lang || undefined);
		} catch (e) {
			return String(num);
		}
	};

	// A running job's stage, e.g. "Posts: 120 of 500"; '' without a stage.
	var stageText = function (stage, processed, total) {
		if (!stage) {
			return '';
		}
		var stages = i18n.stages || {};
		var label = stages[stage] || stage;
		if (!(parseInt(total, 10) > 0)) {
			return label;
		}
		return format(t('stageProgress', '%1$s: %2$s of %3$s'), [label, formatNumber(processed), formatNumber(total)]);
	};

	// JavaScript hooks (wp.hooks). With SCRIPT_DEBUG, a callback that throws
	// is reported once per hook in the console.
	var hookWarned = {};

	// wp.hooks.doAction in a try/catch: a callback that throws does not stop the poller.
	function doAction(name, context) {
		var hooks = window.wp && window.wp.hooks;

		try {
			if (hooks && typeof hooks.doAction === 'function') {
				hooks.doAction(name, context);
			}
		} catch (e) {
			if (perflocaleJobs.debug && !hookWarned[name] && window.console) {
				hookWarned[name] = true;
				window.console.warn('PerfLocale: ' + name + ': a callback threw.');
			}
		}
	}

	/**
	 * @typedef {Object} Job
	 * @property {string} id The job id.
	 * @property {string} type The job type, e.g. bulk_string_translate, bulk_translate or site_translate.
	 * @property {string} status 'queued', 'running', 'complete', 'failed' or 'canceled'.
	 * @property {string} previousStatus The status the screen showed before.
	 * @property {number} progress Percent, 0-100.
	 * @property {string} stage The running stage, or ''.
	 * @property {number} processed Items done in the stage.
	 * @property {number} total Items in the stage.
	 * @property {number} updatedAt Last update, Unix time in seconds.
	 */

	var humanDelta = function (ts) {
		if (!ts) {
			return '';
		}
		var s = Math.max(0, Math.floor(Date.now() / 1000) - ts);
		if (s < 60) {
			return s + 's ' + ago;
		}
		if (s < 3600) {
			return Math.floor(s / 60) + 'm ' + ago;
		}
		return Math.floor(s / 3600) + 'h ' + ago;
	};

	// Reload for jobs the page lists and the server no longer has, once per job in this tab: no storage, no reload.
	var reloadForGone = function (ids) {
		var key = 'perflocale-jobs-gone';
		try {
			var known = (window.sessionStorage.getItem(key) || '').split(',');
			var fresh = ids.filter(function (id) { return known.indexOf(id) === -1; });
			if (!fresh.length) {
				return false;
			}
			window.sessionStorage.setItem(key, known.concat(fresh).join(','));
		} catch (e) {
			return false;
		}
		location.reload();
		return true;
	};

	// 1. Auto-refresh poller - only fires when at least one row is in-flight.
	// Updates the status / progress / updated cells in place rather than
	// replacing the entire tbody. That keeps the per-row action buttons,
	// detail-toggle state, and the expanded detail row (a <tr> below it)
	// from being wiped on each poll tick.
	//
	// When a row transitions to a terminal state we do one full reload so
	// the server-rendered actions cell swaps (cancel → retry/delete).
	var startPolling = function () {
		var anyRunning = document.querySelectorAll(
			'.perflocale-jobs-status.running, .perflocale-jobs-status.queued'
		).length > 0;

		if (!anyRunning || !pollUrl) {
			return;
		}

		// Each job is a <tbody> of its own.
		var table = document.querySelector('.perflocale-jobs-table');
		if (!table) {
			return;
		}

		var pollFailures = 0;
		var paused = false;

		// The in-flight rows on the page: the server reads and checks only these.
		var polledIds = function () {
			var ids = [];
			table.querySelectorAll('[data-perflocale-job-row]').forEach(function (row) {
				if (row.querySelector('.perflocale-jobs-status.running, .perflocale-jobs-status.queued')) {
					ids.push(row.getAttribute('data-perflocale-job-row'));
				}
			});
			return ids;
		};

		// `_locale=user` with the Accept header: core answers in the user's language, as wp-admin does; `locale` is this page's.
		var pollTarget = function (ids) {
			return pollUrl + (pollUrl.indexOf('?') === -1 ? '?' : '&') + '_locale=user&locale=' + encodeURIComponent(perflocaleJobs.locale || '') + ids.map(function (id) {
				return '&include[]=' + encodeURIComponent(id);
			}).join('');
		};

		// As core's Heartbeat: no request while the tab is hidden, one at once when it is shown again.
		var later = function () {
			setTimeout(function () {
				if (document.hidden) {
					paused = true;
					return;
				}
				poll();
			}, 5000);
		};

		document.addEventListener('visibilitychange', function () {
			if (!document.hidden && paused) {
				paused = false;
				poll();
			}
		});

		var poll = function () {
			var ids = polledIds();
			fetch(pollTarget(ids), { headers: { 'X-WP-Nonce': nonce, Accept: 'application/json' } })
				.then(function (r) {
					// A non-2xx (expired REST nonce 403, transient 502/503
					// exactly while jobs hammer the server) must take the
					// SAME bounded-retry path as a network error - mapping
					// it to null used to exit without rescheduling, leaving
					// stale "running" badges frozen forever.
					if (!r.ok) { throw new Error('poll ' + r.status); }
					return r.json();
				})
				.then(function (data) {
					if (!data || !Array.isArray(data.jobs)) {
						throw new Error('poll malformed payload');
					}
					var gone = ids.filter(function (id) {
						return !data.jobs.some(function (j) { return String(j.id) === id; });
					});
					if (gone.length && reloadForGone(gone)) {
						return;
					}
					var stillRunning = false;
					var anyTerminalNow = false;

					data.jobs.forEach(function (j) {
						var status = String(j.status || '');
						if (status === 'queued' || status === 'running') {
							stillRunning = true;
						}
						var row = table.querySelector(
							'[data-perflocale-job-row="' + String(j.id || '').replace(/"/g, '') + '"]'
						);
						if (!row) {
							return;
						}

						// Status cell - preserve the inline error sub-div if any.
						var statusCell = row.querySelector('[data-perflocale-cell="status"]');
						if (statusCell) {
							var span = statusCell.querySelector('.perflocale-jobs-status');
							if (span && !span.classList.contains(status)) {
								if (status === 'complete' || status === 'failed' || status === 'canceled') {
									anyTerminalNow = true;
								}
								var previous = String(span.className).split(' ').filter(function (c) {
									return c !== '' && c !== 'perflocale-jobs-status';
								})[0] || '';
								span.className = 'perflocale-jobs-status ' + status;
								span.textContent = labels[status] || status;

								/**
								 * @hook perflocale.jobs.statusChanged
								 * @kind action
								 * @since 1.0.7.4
								 * @cardinality observed-change
								 * @fires When the Jobs screen's poll sees a row's status differ from the one shown: several per poll are possible, a shown status never fires again, a status between two polls can be skipped. Only while the screen is open, before the reload a finished job causes: synchronous work only (or navigator.sendBeacon).
								 * @context {Object} context
								 * @property {number} context.version 1.
								 * @property {Job} context.job The job, with the fields of the poll response.
								 * @property {string} context.screen 'jobs'.
								 * @example wp.hooks.addAction( 'perflocale.jobs.statusChanged', 'acme/notify', function ( ctx ) {
								 *     if ( ctx.job.type === 'bulk_translate' && ctx.job.status === 'complete' ) { navigator.sendBeacon( '/acme/done', ctx.job.id ); }
								 * } );
								 */
								doAction('perflocale.jobs.statusChanged', {
									version: 1,
									job: {
										id: String(j.id || ''),
										type: String(j.type || ''),
										status: status,
										previousStatus: previous,
										progress: Math.min(100, Math.max(0, j.progress | 0)),
										stage: typeof j.stage === 'string' ? j.stage : '',
										processed: parseInt(j.processed, 10) || 0,
										total: parseInt(j.total, 10) || 0,
										updatedAt: parseInt(j.updated_at, 10) || 0
									},
									screen: 'jobs'
								});
							}
						}

						// Progress cell - replace just the "%" text node + bar value.
						var progressCell = row.querySelector('[data-perflocale-cell="progress"]');
						if (progressCell) {
							progressCell.hidden = status !== 'running';
							var pct = Math.min(100, Math.max(0, j.progress | 0));
							progressCell.firstChild.nodeValue = '\n\t\t\t\t\t' + pct + '%\n\t\t\t\t\t';
							var track = progressCell.querySelector('.perflocale-jobs-progress');
							if (track) {
								track.value = pct;
							}

							var itemsCell = row.querySelector('[data-perflocale-cell="items"]');
							var counted = (parseInt(j.total, 10) || 0) > 1;
							if (itemsCell) {
								// A stage line counts the same items; a job of one item has none worth showing.
								itemsCell.hidden = !counted || !!j.stage;
							}
							if (itemsCell && counted) {
								itemsCell.textContent = format(t('items', '%1$s of %2$s items'), [formatNumber(parseInt(j.processed, 10) || 0), formatNumber(parseInt(j.total, 10))]);
							}

							// The stage line, when the poll reports one: its
							// text, and the progressbar's accessible value.
							var stageCell = progressCell.querySelector('[data-perflocale-cell="stage"]');
							if (stageCell && typeof j.stage === 'string') {
								var text = status === 'running' ? stageText(j.stage, j.processed, j.total) : '';
								stageCell.textContent = text;
								if (track) {
									if (text) {
										track.setAttribute('aria-valuetext', format(t('stageValue', '%1$s%% (%2$s)'), [formatNumber(pct), text]));
									} else {
										track.removeAttribute('aria-valuetext');
									}
								}
							}
						}

						// "X ago" cell - pure text replace.
						var updatedCell = row.querySelector('[data-perflocale-cell="updated"]');
						if (updatedCell) {
							updatedCell.textContent = humanDelta(j.updated_at);
							// The server's full-date title is for the time it rendered; a newer time drops it.
							if (String(parseInt(j.updated_at, 10) || 0) !== updatedCell.getAttribute('data-perflocale-updated-at')) {
								updatedCell.removeAttribute('title');
							}
						}

						var runtimeCell = row.querySelector('[data-perflocale-cell="runtime"]');
						if (runtimeCell && j.run_time) {
							runtimeCell.textContent = j.run_time;
						}

						// A job that started, or went back to the queue, while the page was open.
						var startedCell = row.querySelector('[data-perflocale-cell="started"]');
						if (startedCell && status === 'queued') {
							startedCell.textContent = t('notStarted', 'Not started yet');
							startedCell.removeAttribute('title');
						} else if (startedCell && j.started) {
							startedCell.textContent = j.started;
						}
					});

					if (anyTerminalNow) {
						// One row just finished - server-rendered actions
						// cell needs to swap (cancel → retry/delete). Reload once.
						location.reload();
						return;
					}
					if (stillRunning) {
						pollFailures = 0; // a successful poll clears the transient-error budget
						later();
					}
				})
				.catch(function () {
					// A transient fetch/parse error must not freeze live progress
					// or throw an unhandled rejection; re-arm with a bounded retry
					// so a permanently-down endpoint eventually stops polling.
					if (pollFailures++ < 5) {
						later();
						return;
					}
					// Budget exhausted: say so instead of leaving stale
					// "running" badges that silently stopped updating.
					if (!document.querySelector('.perflocale-jobs-poll-notice')) {
						var notice = document.createElement('div');
						notice.className = 'notice notice-warning perflocale-jobs-poll-notice';
						notice.setAttribute('role', 'status');
						var p = document.createElement('p');
						p.textContent = (window.perflocaleJobs && window.perflocaleJobs.i18n && window.perflocaleJobs.i18n.pollPaused) ||
							'Live updates paused after repeated errors - reload the page to resume.';
						notice.appendChild(p);
						table.parentNode.insertBefore(notice, table);
					}
				});
		};

		later();
	};

	// Render the lazy-loaded detail panel for one job. Pulls args / log /
	// error / engine / blog_id from /jobs/{id} and lays them out as a
	// definition list. Args + result render as JSON in <pre>. Log renders
	// as a <ul> in chronological order. Safely escapes all values.
	var renderDetail = function (data) {
		var rows = [];

		var dt = function (label, value, asPre) {
			if (value === null || value === undefined || value === '') {
				return;
			}
			var inner = asPre
				? '<pre' + (asPre === 'code' ? ' class="is-code"' : '') + '>' + escapeHtml(value) + '</pre>'
				: '<span>' + escapeHtml(value) + '</span>';
			rows.push(
				'<dt>' + escapeHtml(label) + '</dt>' +
				'<dd>' + inner + '</dd>'
			);
		};

		dt(t('id', 'ID'), data.id || '');
		dt(t('type', 'Type'), data.type || '');
		dt(t('engine', 'Engine'), data.engine || '');

		// Prefer the human-readable label the server resolves (display
		// name / username); fall back to the integer user ID only when
		// the server didn't ship a label.
		var createdByLabel = (data.created_by_label && String(data.created_by_label))
			|| (data.created_by ? String(data.created_by) : '');
		dt(t('created_by', 'Created by'), createdByLabel);

		// Blog ID is only meaningful on multisite. Single-site installs
		// always have blog_id=1; surfacing it just adds noise.
		if (isMultisite && data.blog_id) {
			dt(t('blog_id', 'Blog ID'), data.blog_id);
		}

		dt(t('attempts', 'Attempts'), data.attempts || 0);
		var total = parseInt(data.total, 10) || 0;
		var progress = [];
		if (data.progress > 0) {
			progress.push(Math.min(100, data.progress | 0) + '%');
		}
		if (total > 1) {
			progress.push(format(t('items', '%1$s of %2$s items'), [formatNumber(data.processed), formatNumber(total)]));
		}
		dt(t('progress', 'Job progress'), progress.join(' · '));
		if (data.error) {
			dt(t('error', 'Error'), data.error, true);
		}
		if (data.args && typeof data.args === 'object') {
			try {
				dt(t('args', 'Args'), JSON.stringify(data.args, null, 2), 'code');
			} catch (e) {
				dt(t('args', 'Args'), '(unserializable)');
			}
		} else if (data.args_redacted) {
			dt(t('args', 'Args'), data.args_redacted, false);
		}
		if (data.result && typeof data.result === 'object' && Object.keys(data.result).length) {
			try {
				dt(t('result', 'Result'), JSON.stringify(data.result, null, 2), 'code');
			} catch (e) { /* no-op */ }
		}
		if (Array.isArray(data.log) && data.log.length) {
			var items = data.log.map(function (l) {
				var when = l && l.t ? humanDelta(l.t) : '';
				var msg = l && l.m ? l.m : '';
				return '<li><span class="perflocale-jobs-log-when">' +
					escapeHtml(when) + '</span> ' + escapeHtml(msg) + '</li>';
			}).join('');
			rows.push(
				'<dt>' + escapeHtml(t('log', 'Log')) + '</dt>' +
				'<dd><ul class="perflocale-jobs-log">' + items + '</ul></dd>'
			);
		}

		return '<dl class="perflocale-jobs-detail">' + rows.join('') + '</dl>';
	};

	// A refused request's reason: the REST error's message as plain text (alert() renders no HTML), else its status.
	var failureText = function (r) {
		var status = 'HTTP ' + r.status;
		return Promise.resolve()
			.then(function () { return r.json(); })
			.then(function (body) {
				var msg = body && typeof body.message === 'string' ? body.message.replace(/<[^>]*>/g, '').trim() : '';
				return msg ? msg.slice(0, 300) : status;
			}, function () { return status; });
	};

	// 2. Delegated click handler for the cancel and details buttons.
	var wireButtons = function () {
		document.addEventListener('click', function (e) {
			if (!e.target.closest) {
				return;
			}
			var btn = e.target.closest('[data-perflocale-jobs-action]');
			if (!btn) {
				return;
			}
			var action = btn.dataset.perflocaleJobsAction;
			var base = btn.dataset.base;
			var rowNonce = btn.dataset.nonce;
			var jobId = btn.dataset.job;

			// Details toggle: fetch the per-job state on first expand, then
			// cache the rendered detail in the sibling tr. Subsequent clicks
			// just toggle visibility - no extra request.
			if (action === 'details') {
				var detailRow = document.querySelector(
					'[data-perflocale-job-detail="' + (jobId || '').replace(/"/g, '') + '"]'
				);
				if (!detailRow) {
					return;
				}
				var isOpen = !detailRow.hasAttribute('hidden');
				if (isOpen) {
					detailRow.setAttribute('hidden', 'hidden');
					btn.setAttribute('aria-expanded', 'false');
					return;
				}
				detailRow.removeAttribute('hidden');
				btn.setAttribute('aria-expanded', 'true');

				// Only fetch if we haven't already cached the body.
				if (detailRow.dataset.loaded === '1') {
					return;
				}

				fetch(base, { headers: { 'X-WP-Nonce': rowNonce } })
					.then(function (r) { return r.ok ? r.json() : Promise.reject(new Error('HTTP ' + r.status)); })
					.then(function (data) {
						var cell = detailRow.querySelector('.perflocale-jobs-detail-cell');
						if (cell) {
							cell.innerHTML = renderDetail(data);
							detailRow.dataset.loaded = '1';
						}
					})
					.catch(function (err) {
						var cell = detailRow.querySelector('.perflocale-jobs-detail-cell');
						if (cell) {
							cell.innerHTML = '<p class="perflocale-jobs-detail-error">' +
								escapeHtml(String(err && err.message ? err.message : err)) + '</p>';
						}
					});
				return;
			}

			// Retry and Delete are links to their confirm page; only Cancel posts from here.
			if (action !== 'cancel') {
				return;
			}

			btn.disabled = true;
			fetch(base + '/cancel', { method: 'POST', headers: { 'X-WP-Nonce': rowNonce, 'X-PerfLocale-Intent': btn.dataset.intent || '' } })
				.then(function (r) {
					if (r.ok) {
						location.reload();
						return;
					}
					btn.disabled = false;
					return failureText(r).then(function (text) {
						window.alert(format(t('requestFailed', 'Failed: %1$s'), [text]));
					});
				})
				.catch(function (err) {
					btn.disabled = false;
					window.alert(t('requestFailed', 'Failed: %1$s').replace('%1$s', String(err)));
				});
		});
	};

	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', function () {
			wireButtons();
			startPolling();
		});
	} else {
		wireButtons();
		startPolling();
	}
}());
