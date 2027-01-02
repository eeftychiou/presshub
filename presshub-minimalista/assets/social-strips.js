(function () {
	'use strict';

	function initStrip(strip) {
		var track = strip.querySelector('.phm-social-strip-track');
		var prev = strip.querySelector('.phm-strip-prev');
		var next = strip.querySelector('.phm-strip-next');
		if (!track || !prev || !next) {
			return;
		}
		var isVertical = strip.getAttribute('data-orientation') === 'vertical';

		function updateArrows() {
			var pos = isVertical ? track.scrollTop : track.scrollLeft;
			var max = isVertical
				? Math.max(0, track.scrollHeight - track.clientHeight)
				: Math.max(0, track.scrollWidth - track.clientWidth);
			var overflows = max > 2;
			prev.hidden = !overflows;
			next.hidden = !overflows;
			var atStart = pos <= 4;
			var atEnd = pos >= max - 4;
			prev.disabled = atStart;
			prev.setAttribute('aria-disabled', atStart ? 'true' : 'false');
			next.disabled = atEnd;
			next.setAttribute('aria-disabled', atEnd ? 'true' : 'false');
		}

		function scrollByStep(dir) {
			var step = isVertical
				? Math.max(180, Math.round(track.clientHeight * 0.8))
				: Math.max(260, Math.round(track.clientWidth * 0.8));
			var target = (isVertical ? track.scrollTop : track.scrollLeft) + dir * step;
			if (isVertical) {
				track.scrollTo({ top: target, behavior: 'smooth' });
			} else {
				track.scrollTo({ left: target, behavior: 'smooth' });
			}
			window.setTimeout(updateArrows, 120);
			window.setTimeout(updateArrows, 450);
		}

		prev.addEventListener('click', function () {
			scrollByStep(-1);
		});
		next.addEventListener('click', function () {
			scrollByStep(1);
		});
		track.addEventListener('scroll', updateArrows, { passive: true });
		window.addEventListener('resize', updateArrows);
		window.addEventListener('load', updateArrows);
		if (typeof window.ResizeObserver === 'function') {
			var ro = new window.ResizeObserver(updateArrows);
			ro.observe(track);
		}
		updateArrows();
		window.setTimeout(updateArrows, 100);
	}

	function initAll() {
		var strips = document.querySelectorAll('.phm-social-strip');
		for (var i = 0; i < strips.length; i++) {
			initStrip(strips[i]);
		}
	}

	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', initAll);
	} else {
		initAll();
	}
})();
