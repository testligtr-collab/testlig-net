(function () {
  var root = document.querySelector('[data-interactive-player]');
  if (!root) {
    return;
  }
  var frame = root.querySelector('[data-interactive-frame]');
  var status = root.querySelector('[data-interactive-status]');
  var saveUrl = root.getAttribute('data-save-url') || '';
  var csrf = root.getAttribute('data-csrf') || '';
  var guest = root.getAttribute('data-guest') === '1';
  var fullscreen = root.querySelector('[data-interactive-fullscreen]');
  if (fullscreen && frame) {
    fullscreen.addEventListener('click', function () {
      if (frame.requestFullscreen) {
        frame.requestFullscreen();
      }
    });
  }

  function show(message) {
    if (!status) {
      return;
    }
    status.hidden = false;
    status.textContent = message;
  }

  window.addEventListener('message', function (event) {
    if (!frame || event.source !== frame.contentWindow) {
      return;
    }
    var data = event.data;
    if (!data || typeof data !== 'object' || data.type !== 'testlig:game-result') {
      return;
    }
    if (guest || !saveUrl) {
      return;
    }
    var score = Number(data.score);
    if (!Number.isInteger(score) || score < 0 || score > 100000) {
      return;
    }
    var body = new URLSearchParams();
    body.set('_token', csrf);
    body.set('score', String(score));
    var invalid = false;
    [['correct', 200], ['wrong', 200], ['durationSec', 7200], ['bestStreak', 200]].forEach(function (pair) {
      var key = pair[0];
      if (data[key] === undefined || data[key] === null) {
        return;
      }
      var value = Number(data[key]);
      if (!Number.isInteger(value) || value < 0 || value > pair[1]) {
        invalid = true;
        return;
      }
      body.set(key, String(value));
    });
    if (invalid) {
      return;
    }
    fetch(saveUrl, {
      method: 'POST',
      credentials: 'same-origin',
      headers: { 'Content-Type': 'application/x-www-form-urlencoded', Accept: 'application/json' },
      body: body.toString(),
    }).then(function (response) {
      return response.json().then(function (payload) {
        if (response.ok && payload.saved) {
          show('Sonuç kaydedildi.');
          return;
        }
        show('Sonuç kaydedilemedi.');
      });
    }).catch(function () {
      show('Sonuç kaydedilemedi.');
    });
  });
})();
