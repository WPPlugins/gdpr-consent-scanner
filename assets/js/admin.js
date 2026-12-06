(function () {
  "use strict";
  var cfg = window.gdprCsAdmin || {};
  var items = Array.isArray(cfg.catalog) ? cfg.catalog.slice() : [];
  var table = document.getElementById("gdpr-cs-table");
  var status = document.getElementById("gdpr-cs-status");
  if (!table) return;
  var body = table.querySelector("tbody");
  var cats = cfg.categories || [
    ["necessary", "Necessary"],
    ["preferences", "Preferences"],
    ["analytics", "Statistics"],
    ["marketing", "Marketing"],
    ["uncategorized", "Uncategorized"]
  ];
  var types = cfg.types || ["script", "iframe", "cookie", "pixel"];

  function esc(value) {
    return String(value == null ? "" : value).replace(/[&<>"']/g, function (char) {
      return { "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#39;" }[char];
    });
  }

  function options(list, selected) {
    return list.map(function (entry) {
      var value = Array.isArray(entry) ? entry[0] : entry;
      var label = Array.isArray(entry) ? entry[1] : entry;
      return '<option value="' + esc(value) + '"' + (value === selected ? " selected" : "") + ">" + esc(label) + "</option>";
    }).join("");
  }

  function read() {
    var rows = [];
    var trs = body.querySelectorAll("tr[data-id]");
    for (var i = 0; i < trs.length; i++) {
      var tr = trs[i];
      var id = tr.getAttribute("data-id");
      var previous = null;
      for (var j = 0; j < items.length; j++) {
        if (items[j].id === id) previous = items[j];
      }
      var patterns = tr.querySelector(".gdpr-cs-patterns").value.split(/\r?\n/).map(function (line) {
        return line.trim();
      }).filter(Boolean);
      var cookieNames = tr.querySelector(".gdpr-cs-cookies").value.split(/\r?\n/).map(function (line) {
        return line.trim();
      }).filter(Boolean);
      rows.push({
        id: id,
        enabled: tr.querySelector(".gdpr-cs-enabled").checked,
        name: tr.querySelector(".gdpr-cs-name").value.trim(),
        type: tr.querySelector(".gdpr-cs-type").value,
        provider: tr.querySelector(".gdpr-cs-provider").value.trim(),
        category: tr.querySelector(".gdpr-cs-category").value,
        duration: tr.querySelector(".gdpr-cs-duration").value.trim(),
        purpose: tr.querySelector(".gdpr-cs-purpose").value.trim(),
        patterns: patterns,
        selector: tr.querySelector(".gdpr-cs-selector").value.trim(),
        frame_selector: tr.querySelector(".gdpr-cs-frame").value.trim(),
        cookies: cookieNames.map(function (name) {
          var known = previous && Array.isArray(previous.cookies) ? previous.cookies : [];
          var found = null;
          for (var k = 0; k < known.length; k++) {
            if (known[k].name === name) found = known[k];
          }
          return { name: name, duration: found ? found.duration : "", purpose: found ? found.purpose : "" };
        }),
        pages: previous && previous.pages ? previous.pages : [],
        known: !!(previous && previous.known)
      });
    }
    items = rows;
    return rows;
  }

  function render() {
    if (!items.length) {
      body.innerHTML = '<tr><td colspan="10">' + esc(cfg.i18n.empty) + "</td></tr>";
      return;
    }
    body.innerHTML = items.map(function (item) {
      var cookies = (item.cookies || []).map(function (cookie) { return cookie.name; }).join("\n");
      return '<tr data-id="' + esc(item.id) + '">' +
        '<td class="gdpr-cs-check"><input class="gdpr-cs-enabled" type="checkbox"' + (item.enabled === false ? "" : " checked") + "></td>" +
        '<td><input class="gdpr-cs-name regular-text" type="text" value="' + esc(item.name) + '"></td>' +
        '<td><select class="gdpr-cs-type">' + options(types, item.type || "script") + "</select></td>" +
        '<td><input class="gdpr-cs-provider" type="text" value="' + esc(item.provider || "") + '"></td>' +
        '<td><select class="gdpr-cs-category">' + options(cats, item.category || "uncategorized") + "</select></td>" +
        '<td><input class="gdpr-cs-duration" type="text" value="' + esc(item.duration || "") + '"></td>' +
        '<td class="gdpr-cs-wide"><textarea class="gdpr-cs-purpose" rows="2">' + esc(item.purpose || "") + "</textarea></td>" +
        '<td class="gdpr-cs-wide"><textarea class="gdpr-cs-patterns" rows="2" placeholder="pattern">' + esc((item.patterns || []).join("\n")) + "</textarea>" +
        '<textarea class="gdpr-cs-cookies" rows="2" placeholder="cookie">' + esc(cookies) + "</textarea></td>" +
        '<td><input class="gdpr-cs-selector" type="text" value="' + esc(item.selector || "") + '" placeholder=".newsletter"></td>' +
        '<td class="gdpr-cs-frame-cell"><input class="gdpr-cs-frame" type="text" value="' + esc(item.frame_selector || "") + '" placeholder=".video-wrapper iframe">' +
        '<button type="button" class="button-link-delete gdpr-cs-remove">' + esc((cfg.i18n && cfg.i18n.remove) || "Remove") + "</button></td>" +
        "</tr>";
    }).join("");
  }

  function merge(found) {
    read();
    var changed = false;
    found.forEach(function (item) {
      var current = null;
      for (var i = 0; i < items.length; i++) {
        if (items[i].id === item.id) current = items[i];
      }
      if (!current) {
        items.push(item);
        changed = true;
        return;
      }
      var pages = current.pages || [];
      var before = pages.length;
      (item.pages || []).forEach(function (page) {
        if (pages.indexOf(page) === -1) pages.push(page);
      });
      if (pages.length !== before) changed = true;
      current.pages = pages.slice(0, 8);
    });
    if (changed && !table.contains(document.activeElement)) render();
  }

  function apiGet(path) {
    return fetch(cfg.root + path, {
      credentials: "same-origin",
      headers: { "X-WP-Nonce": cfg.nonce }
    }).then(function (response) {
      return response.json().then(function (data) {
        if (!response.ok) throw new Error((data && data.message) || cfg.i18n.error);
        return data;
      });
    });
  }

  function api(path, body) {
    return fetch(cfg.root + path, {
      method: "POST",
      credentials: "same-origin",
      headers: {
        "Content-Type": "application/json",
        "X-WP-Nonce": cfg.nonce
      },
      body: JSON.stringify(body || {})
    }).then(function (response) {
      return response.json().then(function (data) {
        if (!response.ok) throw new Error((data && data.message) || cfg.i18n.error);
        return data;
      });
    });
  }

  document.getElementById("gdpr-cs-add").addEventListener("click", function () {
    read();
    items.push({
      id: "manual_" + Date.now().toString(36),
      name: "",
      provider: "",
      category: "uncategorized",
      type: "script",
      duration: "",
      purpose: "",
      patterns: [],
      selector: "",
      frame_selector: "",
      cookies: [],
      pages: [],
      known: false,
      enabled: true
    });
    render();
  });

  document.getElementById("gdpr-cs-save").addEventListener("click", function () {
    var button = this;
    button.disabled = true;
    api("catalog", { services: read() }).then(function () {
      status.textContent = cfg.i18n.saved;
    }).catch(function (error) {
      status.textContent = error.message || cfg.i18n.error;
    }).then(function () {
      button.disabled = false;
    });
  });

  body.addEventListener("click", function (event) {
    var button = event.target.closest(".gdpr-cs-remove");
    if (!button) return;
    if (!window.confirm(cfg.i18n.confirm)) return;
    var row = button.closest("tr");
    if (row) row.parentNode.removeChild(row);
    read();
    if (!items.length) render();
  });

  var recStart = document.getElementById("gdpr-cs-rec-start");
  var recStop = document.getElementById("gdpr-cs-rec-stop");
  var recStatus = document.getElementById("gdpr-cs-rec-status");
  var recTimer = 0;

  function applyRecording(data) {
    if (!data) return;
    if (data.items && data.items.length) merge(data.items);
    var on = !!data.active;
    if (recStart) recStart.hidden = on;
    if (recStop) recStop.hidden = !on;
    var radios = document.querySelectorAll('input[name="gdpr-cs-rec-scope"]');
    var i;
    for (i = 0; i < radios.length; i++) {
      radios[i].disabled = on;
      if (data.scope && radios[i].value === data.scope) radios[i].checked = true;
    }
    if (recStatus) recStatus.textContent = data.message || "";
    if (on) watchRecording();
    else if (recTimer) {
      clearInterval(recTimer);
      recTimer = 0;
    }
  }

  function watchRecording() {
    if (recTimer) return;
    recTimer = setInterval(function () {
      if (document.hidden) return;
      apiGet("record/status").then(applyRecording).catch(function () {});
    }, 5000);
  }

  if (recStart) {
    recStart.addEventListener("click", function () {
      var picked = document.querySelector('input[name="gdpr-cs-rec-scope"]:checked');
      recStart.disabled = true;
      api("record/start", { scope: picked ? picked.value : "admin" }).then(applyRecording).catch(function (error) {
        if (recStatus) recStatus.textContent = error.message || cfg.i18n.error;
      }).then(function () {
        recStart.disabled = false;
      });
    });
  }

  if (recStop) {
    recStop.addEventListener("click", function () {
      recStop.disabled = true;
      api("record/stop", {}).then(applyRecording).catch(function (error) {
        if (recStatus) recStatus.textContent = error.message || cfg.i18n.error;
      }).then(function () {
        recStop.disabled = false;
      });
    });
  }

  render();
  applyRecording(cfg.recording);
})();
