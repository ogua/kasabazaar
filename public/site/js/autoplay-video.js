/* Plays .js-autoplay-video clips while they are on screen; a visitor's own pause is respected. */
(function () {
   'use strict';

   if (!('IntersectionObserver' in window) || window.matchMedia('(prefers-reduced-motion: reduce)').matches) {
      return;
   }

   document.querySelectorAll('.js-autoplay-video').forEach(function (video) {
      var autoPaused = false;
      var userPaused = false;

      // The pause event fires after pause() returns, so the flag is cleared here, not by the caller.
      video.addEventListener('pause', function () {
         userPaused = !autoPaused;
         autoPaused = false;
      });
      video.addEventListener('play', function () { userPaused = false; });

      new IntersectionObserver(function (entries) {
         entries.forEach(function (entry) {
            if (entry.isIntersecting && !userPaused) {
               video.play().catch(function () {});
            } else if (!entry.isIntersecting && !video.paused) {
               autoPaused = true;
               video.pause();
            }
         });
      }, { threshold: 0.4 }).observe(video);
   });
})();
