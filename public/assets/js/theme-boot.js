// Runs before the page is drawn: applies the display choices kept on this device. A classic script, because inline code is blocked.
(function () {
  try {
    var root = document.documentElement;
    ['theme', 'text', 'motion'].forEach(function (key) {
      var value = window.localStorage.getItem('aryahub.' + key);
      if (value) { root.setAttribute('data-' + key, value); }
    });
  } catch (error) { /* storage blocked: the device setting decides */ }
}());
