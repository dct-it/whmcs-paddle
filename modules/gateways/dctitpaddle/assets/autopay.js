/* "Change card" on the page with the automatic payments. The card is typed in Paddle's window. */
(function () {
  'use strict';

  var root = document.querySelector('[data-dctitpaddle]');
  if (!root || !window.Paddle) {
    return;
  }

  var data = JSON.parse(root.getAttribute('data-dctitpaddle'));
  var message = root.querySelector('.dctitpaddle-message');
  var current = null;

  function busy(isBusy) {
    root.querySelectorAll('button').forEach(function (button) {
      button.disabled = isBusy;
    });
  }

  function failed(text) {
    message.textContent = text || data.failed;
    message.hidden = false;
    busy(false);
  }

  function send(form, action, transaction) {
    var body = new FormData(form);
    body.set('action', action);
    if (transaction) {
      body.set('transaction', transaction);
    }
    return fetch(data.action, { method: 'POST', body: body, credentials: 'same-origin' }).then(function (response) {
      return response.json();
    });
  }

  function finish() {
    var go = function () {
      window.location.href = data.action + '?done=card';
    };
    // Paddle needs a moment to finish it. The webhook does the same work, if this is too early.
    window.setTimeout(function () {
      send(current.form, 'card-done', current.transaction).then(go, go);
    }, 3000);
  }

  if (data.sandbox) {
    window.Paddle.Environment.set('sandbox');
  }
  window.Paddle.Initialize({
    token: data.token,
    eventCallback: function (event) {
      if (event.name === 'checkout.completed') {
        current.isDone = true;
        finish();
      } else if (event.name === 'checkout.closed' && !(current && current.isDone)) {
        busy(false);
      }
    }
  });

  root.querySelectorAll('form[data-card]').forEach(function (form) {
    form.addEventListener('submit', function (event) {
      event.preventDefault();
      message.hidden = true;
      busy(true);
      send(form, 'card').then(function (answer) {
        if (!answer.transactionId) {
          failed(answer.message);
          return;
        }
        current = { form: form, transaction: answer.transactionId, isDone: false };
        window.Paddle.Checkout.open({
          transactionId: answer.transactionId,
          settings: { displayMode: 'overlay', theme: 'light', allowLogout: false }
        });
      }).catch(function () {
        failed();
      });
    });
  });
})();
