/* Opens Paddle's payment window on the invoice, and waits for the confirmation after it. */
(function () {
  'use strict';

  var root = document.querySelector('[data-dctitpaddle]');
  if (!root) {
    return;
  }

  var data = JSON.parse(root.getAttribute('data-dctitpaddle'));
  var message = root.querySelector('.dctitpaddle-message');
  var buttons = root.querySelectorAll('button');
  var completed = false;

  function show(text) {
    message.textContent = text || '';
    message.hidden = !text;
  }

  function busy(isBusy) {
    buttons.forEach(function (button) {
      button.disabled = isBusy;
    });
  }

  function send(form) {
    return fetch(data.action, {
      method: 'POST',
      body: form,
      credentials: 'same-origin',
      headers: { Accept: 'application/json' }
    }).then(function (response) {
      return response.json();
    });
  }

  function setUp() {
    if (!window.Paddle) {
      return false;
    }
    if (!window.Paddle.Initialized) {
      if (data.sandbox) {
        window.Paddle.Environment.set('sandbox');
      }
      window.Paddle.Initialize({ token: data.token, eventCallback: onEvent });
    }
    return true;
  }

  function onEvent(event) {
    if (event.name === 'checkout.completed') {
      completed = true;
      window.setTimeout(function () {
        window.location.href = data.doneUrl;
      }, 1500);
    } else if (event.name === 'checkout.closed') {
      if (completed) {
        window.location.href = data.doneUrl;
      } else {
        busy(false);
      }
    }
  }

  function open(answer) {
    var options = {
      transactionId: answer.transactionId,
      settings: {
        displayMode: 'overlay',
        variant: 'one-page',
        theme: 'light',
        allowLogout: false
      }
    };
    if (answer.customerAuthToken) {
      options.customerAuthToken = answer.customerAuthToken;
    }
    window.Paddle.Checkout.open(options);
  }

  function pay(form, submitter) {
    show('');
    busy(true);

    var body = new FormData(form);
    body.append('ajax', '1');
    if (submitter && submitter.name) {
      body.append(submitter.name, submitter.value);
    }

    send(body).then(function (answer) {
      if (answer.reload) {
        window.location.href = answer.reload;
      } else if (answer.transactionId && setUp()) {
        open(answer);
      } else {
        show(answer.message || data.messages.failed);
        busy(false);
      }
    }).catch(function () {
      show(data.messages.failed);
      busy(false);
    });
  }

  function wait(attempt, unpaid) {
    var body = new FormData();
    body.append('action', 'status');
    body.append('invoiceid', data.invoice);

    send(body).catch(function () {
      return {};
    }).then(function (answer) {
      unpaid += answer.unpaid ? 1 : 0;
      if (answer.paid || unpaid > 1) {
        window.location.href = data.viewUrl;
      } else if (attempt < 20) {
        window.setTimeout(function () {
          wait(attempt + 1, unpaid);
        }, 3000);
      } else {
        root.querySelector('p').textContent = data.messages.slow;
      }
    });
  }

  if (data.waiting) {
    wait(0, 0);
    return;
  }

  var form = root.querySelector('form');
  if (!form) {
    return;
  }

  form.addEventListener('submit', function (event) {
    event.preventDefault();
    pay(form, event.submitter);
  });

  if (data.start) {
    window.history.replaceState(null, '', data.viewUrl);
    pay(form, form.querySelector('button'));
  }
})();
