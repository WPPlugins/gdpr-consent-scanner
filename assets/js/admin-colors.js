(function () {
  "use strict";

  var pickers = document.querySelectorAll(".gdpr-cs-picker");
  if (!pickers.length) return;

  function clamp(value, min, max) {
    return Math.min(max, Math.max(min, value));
  }

  function byte(value) {
    var hex = clamp(Math.round(value), 0, 255).toString(16);
    return hex.length < 2 ? "0" + hex : hex;
  }

  function parseHex(value) {
    var match = /^#([0-9a-f]{6})$/i.exec(String(value || "").trim());
    if (!match) return null;
    var color = parseInt(match[1], 16);
    return { r: (color >> 16) & 255, g: (color >> 8) & 255, b: color & 255 };
  }

  function toHex(r, g, b) {
    return "#" + byte(r) + byte(g) + byte(b);
  }

  function rgbToHsv(r, g, b) {
    r /= 255;
    g /= 255;
    b /= 255;
    var max = Math.max(r, g, b);
    var min = Math.min(r, g, b);
    var delta = max - min;
    var hue = 0;
    if (delta) {
      if (max === r) hue = ((g - b) / delta) % 6;
      else if (max === g) hue = (b - r) / delta + 2;
      else hue = (r - g) / delta + 4;
      hue *= 60;
      if (hue < 0) hue += 360;
    }
    return { h: hue, s: max === 0 ? 0 : (delta / max) * 100, v: max * 100 };
  }

  function hsvToRgb(h, s, v) {
    s /= 100;
    v /= 100;
    var c = v * s;
    var x = c * (1 - Math.abs((h / 60) % 2 - 1));
    var m = v - c;
    var r = 0;
    var g = 0;
    var b = 0;
    if (h < 60) { r = c; g = x; }
    else if (h < 120) { r = x; g = c; }
    else if (h < 180) { g = c; b = x; }
    else if (h < 240) { g = x; b = c; }
    else if (h < 300) { r = x; b = c; }
    else { r = c; b = x; }
    return { r: (r + m) * 255, g: (g + m) * 255, b: (b + m) * 255 };
  }

  function closePanels() {
    var panels = document.querySelectorAll(".gdpr-cs-picker__panel");
    var swatches = document.querySelectorAll(".gdpr-cs-picker__swatch");
    for (var i = 0; i < panels.length; i++) panels[i].hidden = true;
    for (var j = 0; j < swatches.length; j++) swatches[j].setAttribute("aria-expanded", "false");
  }

  Array.prototype.forEach.call(pickers, function (root) {
    var hex = root.querySelector(".gdpr-cs-picker__hex");
    var swatch = root.querySelector(".gdpr-cs-picker__swatch");
    var panel = root.querySelector(".gdpr-cs-picker__panel");
    var mode = root.querySelector(".gdpr-cs-picker__mode");
    var rgbWrap = root.querySelector(".gdpr-cs-picker__rgb");
    var red = root.querySelector(".gdpr-cs-picker__r");
    var green = root.querySelector(".gdpr-cs-picker__g");
    var blue = root.querySelector(".gdpr-cs-picker__b");
    var field = root.querySelector(".gdpr-cs-picker__sv");
    var cursor = root.querySelector(".gdpr-cs-picker__cursor");
    var hue = root.querySelector(".gdpr-cs-picker__hue");
    var fallback = root.getAttribute("data-default") || "#ffffff";
    var state = { h: 0, s: 0, v: 100 };
    var painting = false;

    function paint() {
      var rgb = hsvToRgb(state.h, state.s, state.v);
      var value = toHex(rgb.r, rgb.g, rgb.b);
      painting = true;
      hex.value = value;
      red.value = String(Math.round(rgb.r));
      green.value = String(Math.round(rgb.g));
      blue.value = String(Math.round(rgb.b));
      painting = false;
      swatch.style.background = value;
      field.style.backgroundColor = "hsl(" + state.h + ",100%,50%)";
      cursor.style.left = state.s + "%";
      cursor.style.top = (100 - state.v) + "%";
      hue.value = String(Math.round(state.h));
    }

    function fromHex(value) {
      var parsed = parseHex(value) || parseHex(fallback);
      if (!parsed) return;
      var hsv = rgbToHsv(parsed.r, parsed.g, parsed.b);
      state.h = hsv.h;
      state.s = hsv.s;
      state.v = hsv.v;
      paint();
    }

    swatch.addEventListener("click", function () {
      var willOpen = panel.hidden;
      closePanels();
      if (!willOpen) return;
      fromHex(hex.value);
      panel.hidden = false;
      swatch.setAttribute("aria-expanded", "true");
    });

    mode.addEventListener("change", function () {
      var useHex = mode.value !== "rgb";
      hex.hidden = !useHex;
      rgbWrap.hidden = useHex;
      if (useHex) hex.focus();
      else red.focus();
    });

    hex.addEventListener("input", function () {
      if (!painting && parseHex(hex.value)) fromHex(hex.value);
    });
    hex.addEventListener("change", function () {
      fromHex(hex.value);
    });

    function fromChannels() {
      if (painting) return;
      var hsv = rgbToHsv(Number(red.value), Number(green.value), Number(blue.value));
      state.h = hsv.h;
      state.s = hsv.s;
      state.v = hsv.v;
      paint();
    }
    red.addEventListener("input", fromChannels);
    green.addEventListener("input", fromChannels);
    blue.addEventListener("input", fromChannels);

    function point(event) {
      var rect = field.getBoundingClientRect();
      state.s = clamp((event.clientX - rect.left) / rect.width, 0, 1) * 100;
      state.v = (1 - clamp((event.clientY - rect.top) / rect.height, 0, 1)) * 100;
      paint();
    }
    field.addEventListener("pointerdown", function (event) {
      field.setPointerCapture(event.pointerId);
      point(event);
    });
    field.addEventListener("pointermove", function (event) {
      if (field.hasPointerCapture(event.pointerId)) point(event);
    });

    hue.addEventListener("input", function () {
      state.h = Number(hue.value);
      paint();
    });

    fromHex(hex.value);
  });

  document.addEventListener("click", function (event) {
    if (!event.target.closest(".gdpr-cs-picker")) closePanels();
  });
  document.addEventListener("keydown", function (event) {
    if (event.key === "Escape") closePanels();
  });
})();
