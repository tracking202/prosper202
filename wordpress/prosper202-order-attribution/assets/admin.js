(function () {
	'use strict';
	var words = window.prosper202Admin || {};
	var live = document.createElement('div');
	live.className = 'screen-reader-text';
	live.setAttribute('role', 'status');
	document.body.appendChild(live);

	/* Copy buttons */
	document.addEventListener('click', function (event) {
		var button = event.target.closest('[data-p202-copy]');
		if (!button) {
			return;
		}
		var field = document.getElementById(button.getAttribute('data-p202-copy'));
		var label = button.innerHTML;
		function say(text) {
			button.textContent = text;
			live.textContent = text;
			setTimeout(function () {
				button.innerHTML = label;
			}, 2000);
		}
		function byHand() {
			field.focus();
			field.select();
			var done = false;
			try {
				done = document.execCommand('copy');
			} catch (e) {
				done = false;
			}
			say(done ? words.copied : words.copyFailed);
		}
		if (button.textContent === words.copied || button.textContent === words.copyFailed) {
			return;
		}
		/* The clipboard is closed to pages without https. */
		if (navigator.clipboard && window.isSecureContext) {
			navigator.clipboard.writeText(field.value).then(function () {
				say(words.copied);
			}, byHand);
		} else {
			byHand();
		}
	});

	/* Opening and closing rows of the report */
	var tree = document.querySelector('[data-p202-tree]');
	var kept = {};
	function under(path) {
		return Array.prototype.filter.call(tree.querySelectorAll('tr[data-parent]'), function (row) {
			var parent = row.getAttribute('data-parent');
			return parent === path || parent.indexOf(path + '/') === 0;
		});
	}
	function remember() {
		var address = new URL(window.location.href);
		Array.from(address.searchParams.keys()).forEach(function (name) {
			if (/^open(\[|$)/.test(name)) {
				address.searchParams.delete(name);
			}
		});
		tree.querySelectorAll('a[aria-expanded="true"]').forEach(function (link) {
			address.searchParams.append('open[]', link.closest('tr').getAttribute('data-path'));
		});
		window.history.replaceState(null, '', address);
	}
	function put(row, html) {
		row.insertAdjacentHTML('afterend', html);
	}
	if (tree && window.fetch && window.URL) {
		tree.addEventListener('click', function (event) {
			var link = event.target.closest('a.p202-open');
			if (!link || event.button !== 0 || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) {
				return;
			}
			event.preventDefault();
			var row = link.closest('tr');
			var path = row.getAttribute('data-path');
			if (link.getAttribute('aria-busy') === 'true') {
				return;
			}
			if (link.getAttribute('aria-expanded') === 'true') {
				under(path).forEach(function (one) {
					one.remove();
				});
				link.setAttribute('aria-expanded', 'false');
				remember();
				return;
			}
			function open(html) {
				put(row, html);
				link.setAttribute('aria-expanded', 'true');
				remember();
			}
			if (kept[path]) {
				open(kept[path]);
				return;
			}
			var address = new URL(link.href);
			address.searchParams.set('below', path);
			link.setAttribute('aria-busy', 'true');
			live.textContent = words.loading;
			window.fetch(address, { credentials: 'same-origin' }).then(function (answer) {
				/* A signed-out session answers 200 with the sign-in page. */
				if (!answer.ok || answer.redirected) {
					throw new Error('refused');
				}
				return answer.text();
			}).then(function (html) {
				if (html.trim().indexOf('<tr') !== 0) {
					throw new Error('not rows');
				}
				kept[path] = html;
				live.textContent = '';
				open(html);
			}).catch(function () {
				var old = row.querySelector('.p202-error');
				var note = old || document.createElement('span');
				note.className = 'p202-error p202-note';
				note.textContent = words.failed;
				live.textContent = words.failed;
				if (!old) {
					row.cells[0].appendChild(note);
				}
			}).then(function () {
				link.removeAttribute('aria-busy');
			});
		});
		tree.addEventListener('toggle', function (event) {
			if (event.target.open && event.target.classList.contains('p202-name')) {
				event.target.querySelector('input[type="text"]').focus();
			}
		}, true);
	}

	/* What a bar of the chart holds */
	document.querySelectorAll('[data-p202-chart]').forEach(function (plot) {
		var tip = null;
		var names = Array.prototype.map.call(plot.parentNode.querySelectorAll('.p202-key'), function (key) {
			return key.textContent;
		});
		function hide() {
			if (tip) {
				tip.remove();
				tip = null;
			}
		}
		plot.addEventListener('pointerover', function (event) {
			var bar = event.target.closest('.p202-bar');
			if (!bar) {
				return;
			}
			hide();
			tip = document.createElement('div');
			tip.className = 'p202-tip';
			var title = document.createElement('b');
			title.textContent = bar.getAttribute('data-title');
			tip.appendChild(title);
			['ad', 'other'].forEach(function (part, i) {
				var line = document.createElement('div');
				line.textContent = names[i] + ': ' + bar.getAttribute('data-' + part);
				tip.appendChild(line);
			});
			plot.appendChild(tip);
			var box = plot.getBoundingClientRect();
			var at = bar.getBoundingClientRect();
			/* Beside the bar, on the side with more room. */
			var left = at.left - box.left > box.width / 2 ? at.left - box.left - tip.offsetWidth - 8 : at.right - box.left + 8;
			tip.style.left = Math.max(0, Math.min(left, box.width - tip.offsetWidth)) + 'px';
		});
		plot.addEventListener('pointerleave', hide);
	});
}());
