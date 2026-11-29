/**
 * @file
 * Interstitial video modal behavior.
 *
 * Supports two video sources:
 * - 'youtube': an embedded YouTube iframe (controlled via postMessage).
 * - 'local': a self-hosted file played with the HTML5 <video> element.
 *
 * All analytics are pushed to window.dataLayer (Google Tag Manager).
 */
(function (Drupal, once) {
  'use strict';

  const AD_TYPE = 'video_interstitial';

  /**
   * Player wrapper for the embedded YouTube iframe.
   */
  function createYoutubePlayer(iframe) {
    function command(func, args) {
      if (iframe.contentWindow) {
        iframe.contentWindow.postMessage(JSON.stringify({ event: 'command', func: func, args: args || [] }), '*');
      }
    }

    return {
      start: function () {
        // Load iframe source now that the modal is visible to trigger autoplay reliably.
        if (iframe.dataset.src) {
          iframe.src = iframe.dataset.src;
        }
      },
      setMuted: function (muted) {
        if (muted) {
          command('mute');
        }
        else {
          command('unMute');
          command('setVolume', [100]);
        }
      },
      stop: function () {
        iframe.src = '';
      },
      analyticsData: function () {
        return {};
      }
    };
  }

  /**
   * Player wrapper for a self-hosted HTML5 video.
   *
   * Pushes video_start / video_progress / video_complete events to the
   * dataLayer using the same event and parameter names that GA4 enhanced
   * measurement uses for embedded YouTube videos, so that the self-hosted
   * video can be reported side by side with YouTube views.
   */
  function createHtml5Player(video, isVisible) {
    const progressThresholds = [10, 25, 50, 75];
    const reachedThresholds = {};
    let started = false;
    let completed = false;
    let maxPercent = 0;

    function videoUrl() {
      return video.currentSrc || video.src || video.dataset.src || '';
    }

    function duration() {
      return isFinite(video.duration) ? video.duration : 0;
    }

    function currentPercent() {
      const total = duration();
      return total ? Math.min(100, Math.floor((video.currentTime / total) * 100)) : 0;
    }

    function pushVideoEvent(eventName, percent) {
      window.dataLayer.push({
        event: eventName,
        ad_type: AD_TYPE,
        video_source: 'local',
        video_provider: 'self_hosted',
        video_title: video.dataset.title || '',
        video_url: videoUrl(),
        video_duration: Math.round(duration()),
        video_current_time: Math.round(video.currentTime || 0),
        video_percent: percent,
        visible: isVisible()
      });
    }

    video.addEventListener('playing', function () {
      if (!started) {
        started = true;
        pushVideoEvent('video_start', 0);
      }
    });

    video.addEventListener('timeupdate', function () {
      const percent = currentPercent();
      maxPercent = Math.max(maxPercent, percent);
      progressThresholds.forEach(function (threshold) {
        if (percent >= threshold && !reachedThresholds[threshold]) {
          reachedThresholds[threshold] = true;
          pushVideoEvent('video_progress', threshold);
        }
      });
    });

    video.addEventListener('ended', function () {
      maxPercent = 100;
      if (!completed) {
        completed = true;
        pushVideoEvent('video_complete', 100);
      }
    });

    return {
      start: function () {
        video.muted = true;
        if (video.dataset.src) {
          video.src = video.dataset.src;
        }
        const playPromise = video.play();
        if (playPromise && typeof playPromise.catch === 'function') {
          playPromise.catch(function () {
            // Autoplay was blocked (e.g. iOS low power mode). Show native
            // controls so the user can start the video manually.
            video.controls = true;
          });
        }
      },
      setMuted: function (muted) {
        video.muted = muted;
        if (!muted) {
          video.volume = 1;
          // Unmuting is a user gesture, so playback is allowed now even if
          // autoplay was blocked earlier.
          if (video.paused && !video.ended) {
            video.play().catch(function () {});
          }
        }
      },
      stop: function () {
        video.pause();
        video.removeAttribute('src');
        video.load();
      },
      analyticsData: function () {
        return {
          video_provider: 'self_hosted',
          video_title: video.dataset.title || '',
          video_url: videoUrl(),
          video_duration: Math.round(duration()),
          video_current_time: Math.round(video.currentTime || 0),
          video_percent: maxPercent
        };
      }
    };
  }

  Drupal.behaviors.konsolifinInterstitial = {
    attach: function (context, settings) {
      const elements = once('konsolifin-interstitial', '#konsolifin-interstitial-modal', context);
      if (!elements.length) {
        return;
      }

      const modal = elements[0];
      const closeBtn = document.getElementById('konsolifin-interstitial-close');
      const unmuteBtn = document.getElementById('konsolifin-interstitial-unmute');
      const videoSource = modal.dataset.videoSource || 'youtube';
      let isMuted = true;
      let openTime = 0;
      let isClosed = false;

      window.dataLayer = window.dataLayer || [];

      function isVisible() {
        return !isClosed && document.visibilityState === 'visible';
      }

      let player = null;
      const videoEl = modal.querySelector('video');
      const iframe = modal.querySelector('iframe');
      if (videoSource === 'local' && videoEl) {
        player = createHtml5Player(videoEl, isVisible);
      }
      else if (iframe) {
        player = createYoutubePlayer(iframe);
      }

      function pushAdEvent(eventName, extra) {
        window.dataLayer.push(Object.assign({
          event: eventName,
          ad_type: AD_TYPE,
          video_source: videoSource
        }, extra || {}));
      }

      // Check if we already showed it within the interval
      const cookieName = 'konsolifin_interstitial_seen';

      function getCookie(name) {
        const value = `; ${document.cookie}`;
        const parts = value.split(`; ${name}=`);
        if (parts.length === 2) return parts.pop().split(';').shift();
        return null;
      }

      function setCookie(name, value, hours) {
        let expires = '';
        if (hours) {
          const date = new Date();
          date.setTime(date.getTime() + (hours * 60 * 60 * 1000));
          expires = '; expires=' + date.toUTCString();
        }
        document.cookie = name + '=' + (value || '') + expires + '; path=/';
      }

      function closeModal(method) {
        if (isClosed) {
          return;
        }

        const durationSeconds = openTime ? Math.round((Date.now() - openTime) / 1000) : 0;
        pushAdEvent('interstitial_ad_close', Object.assign({
          close_method: method || 'button',
          watch_duration_seconds: durationSeconds
        }, player ? player.analyticsData() : {}));

        isClosed = true;
        modal.style.display = 'none';
        // Stop the video completely
        if (player) {
          player.stop();
        }
      }

      if (!getCookie(cookieName)) {
        // Show modal
        modal.style.display = 'flex';
        openTime = Date.now();

        // Push impression event to dataLayer
        pushAdEvent('interstitial_ad_impression');

        if (player) {
          player.start();
        }

        // Unmute / Mute toggle event
        if (unmuteBtn) {
          unmuteBtn.addEventListener('click', function () {
            if (!player) {
              return;
            }

            const icon = unmuteBtn.querySelector('.icon');
            const label = unmuteBtn.querySelector('.label');

            if (isMuted) {
              player.setMuted(false);
              if (icon) icon.textContent = '🔊';
              if (label) label.textContent = 'Mykistä (Mute)';
              isMuted = false;

              // Push unmute event to dataLayer
              pushAdEvent('interstitial_ad_unmute');
            } else {
              player.setMuted(true);
              if (icon) icon.textContent = '🔇';
              if (label) label.textContent = 'Kytke äänet (Unmute)';
              isMuted = true;
            }
          });
        }

        // Close modal events
        if (closeBtn) {
          closeBtn.addEventListener('click', function () {
            closeModal('button');
          });
        }

        // Close when clicking outside content (on overlay backdrop)
        modal.addEventListener('click', function (e) {
          if (e.target === modal) {
            closeModal('backdrop');
          }
        });

        // Close on ESC key
        document.addEventListener('keydown', function (e) {
          if (e.key === 'Escape' && modal.style.display !== 'none') {
            closeModal('esc');
          }
        });

        // Set cookie so it won't show again for configured interval
        const intervalHours = settings.konsolifin_ads && settings.konsolifin_ads.interstitial_interval !== undefined
          ? parseInt(settings.konsolifin_ads.interstitial_interval, 10)
          : 24;
        setCookie(cookieName, '1', intervalHours);
      }
    }
  };
})(Drupal, once);
