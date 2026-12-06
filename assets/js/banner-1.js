(function () {
  "use strict";
  var cfg = window.gdprConsentConfig;
  if (!cfg) return;
  var root = document.getElementById("gdpr-cs");
  if (!root) return;
  var badge = document.getElementById("gdpr-cs-badge");
  var listEl = document.getElementById("gdpr-cs-list");
  var key = cfg.cookie || "gdpr_consent_status";
  var days = cfg.days || 180;
  var busy = false;
  var listLoaded = false;
  var opener = null;

  function readState() {
    var raw = "";
    try { raw = localStorage.getItem(key) || ""; } catch (e) {}
    if (!raw) {
      var match = document.cookie.match(new RegExp("(?:^|; )" + key.replace(/[.*+?^${}()|[\]\\]/g, "\\$&") + "=([^;]*)"));
      if (match) {
        try { raw = decodeURIComponent(match[1]); } catch (e) { raw = ""; }
      }
    }
    var state = null;
    if (raw) {
      try { state = JSON.parse(raw); } catch (e) { state = null; }
    }
    if (!state || state.v !== cfg.version || !state.c || !state.t || (Date.now() - state.t) > days * 86400000) {
      return null;
    }
    state.c.necessary = true;
    return state;
  }

  function writeState(action, categories) {
    var state = { v: cfg.version, t: Date.now(), c: categories };
    var raw = JSON.stringify(state);
    try { localStorage.setItem(key, raw); } catch (e) {}
    var secure = location.protocol === "https:" ? ";Secure" : "";
    document.cookie = key + "=" + encodeURIComponent(raw) + ";Path=/;Max-Age=" + (days * 86400) + ";SameSite=Lax" + secure;
    window.__gdprCsState = state;
    log(action, categories);
    return state;
  }

  function safeUrl(value) {
    if (!value) return "";
    var url = String(value).replace(/^[\s\u0000]+/, "");
    var low = url.slice(0, 20).toLowerCase();
    if (low.indexOf("javascript:") === 0 || low.indexOf("data:") === 0 || low.indexOf("vbscript:") === 0 || low.indexOf("blob:") === 0) {
      return "";
    }
    return url;
  }

  function unlock(categories) {
    var nodes = document.querySelectorAll("script[data-consent-category],iframe[data-consent-category],img[data-consent-category],link[data-consent-category]");
    for (var i = 0; i < nodes.length; i++) {
      var el = nodes[i];
      var cat = el.getAttribute("data-consent-category");
      if (!categories[cat]) continue;
      if (el.tagName === "SCRIPT") {
        if ((el.getAttribute("type") || "").toLowerCase() !== "text/plain") continue;
        var script = document.createElement("script");
        var src = safeUrl(el.getAttribute("data-consent-src"));
        if (el.getAttribute("data-consent-src") && !src) continue;
        if (src) {
          script.src = src;
          script.async = false;
        } else {
          script.text = el.textContent || "";
        }
        if (el.getAttribute("data-consent-type") === "module") script.type = "module";
        ["nonce", "integrity", "crossorigin", "referrerpolicy", "id", "charset"].forEach(function (name) {
          var value = el.getAttribute(name);
          if (value) script.setAttribute(name, value);
        });
        if (el.parentNode) el.parentNode.replaceChild(script, el);
      } else if (el.tagName === "IFRAME" || el.tagName === "IMG") {
        var source = safeUrl(el.getAttribute("data-consent-src"));
        if (source) el.setAttribute("src", source);
        var srcset = el.getAttribute("data-consent-srcset");
        if (srcset) el.setAttribute("srcset", srcset);
      } else if (el.tagName === "LINK") {
        var href = safeUrl(el.getAttribute("data-consent-href"));
        if (href) el.setAttribute("href", href);
      }
    }
    placeFrames();
  }

  function lostGrant(previous, categories) {
    if (!previous || !previous.c) return false;
    return ["preferences", "analytics", "marketing"].some(function (cat) {
      return previous.c[cat] && !categories[cat];
    });
  }

  function categoriesFrom(action) {
    if (action === "accept") {
      return { necessary: true, preferences: true, analytics: true, marketing: true };
    }
    if (action === "reject") {
      return { necessary: true, preferences: false, analytics: false, marketing: false };
    }
    var out = { necessary: true, preferences: false, analytics: false, marketing: false };
    ["preferences", "analytics", "marketing"].forEach(function (cat) {
      var input = root.querySelector('[data-cat="' + cat + '"]');
      out[cat] = !!(input && input.checked);
    });
    return out;
  }

  function log(action, categories) {
    if (!cfg.log || !cfg.token) return;
    var body = JSON.stringify({
      token: cfg.token,
      action: action,
      categories: categories,
      policy_version: cfg.version,
      page_url: location.href
    });
    if (window.fetch) {
      fetch(cfg.log, {
        method: "POST",
        headers: { "Content-Type": "application/json", "X-GDPR-Token": cfg.token },
        body: body,
        keepalive: true,
        credentials: "omit",
        mode: "same-origin"
      }).catch(function () {});
      return;
    }
    if (navigator.sendBeacon) {
      navigator.sendBeacon(cfg.log, new Blob([body], { type: "application/json" }));
    }
  }

  function show(panel) {
    var panels = root.querySelectorAll("[data-gdpr-panel]");
    for (var i = 0; i < panels.length; i++) {
      panels[i].hidden = panels[i].getAttribute("data-gdpr-panel") !== panel;
    }
  }

  function focusPanel() {
    var button = root.querySelector("[data-gdpr-panel]:not([hidden]) .gdpr-cs__btn");
    if (button) button.focus();
  }

  function openBanner(panel) {
    show(panel);
    root.hidden = false;
    if (badge) badge.hidden = true;
    if (panel === "prefs") {
      var state = readState();
      ["preferences", "analytics", "marketing"].forEach(function (cat) {
        var input = root.querySelector('[data-cat="' + cat + '"]');
        if (input) input.checked = !!(state && state.c && state.c[cat]);
      });
      loadServices();
    }
    focusPanel();
  }

  function closeBanner() {
    root.hidden = true;
    if (badge && readState()) badge.hidden = false;
    if (opener && opener.focus) opener.focus();
  }

  function apply(action) {
    if (busy) return;
    busy = true;
    var previous = readState();
    var categories = categoriesFrom(action);
    var reload = lostGrant(previous, categories);
    var hadGrant = previous && previous.c && (previous.c.preferences || previous.c.analytics || previous.c.marketing);
    var logged = "custom";
    if (action === "accept") logged = "accept_all";
    else if (reload || (action === "reject" && hadGrant)) logged = "revoke";
    else if (action === "reject") logged = "reject_all";
    writeState(logged, categories);
    if (reload) {
      location.reload();
      return;
    }
    unlock(categories);
    busy = false;
    closeBanner();
  }

  function loadServices() {
    if (listLoaded || !listEl) return;
    listLoaded = true;
    listEl.hidden = false;
    listEl.textContent = (cfg.i18n && cfg.i18n.loading) || "";
    fetch(cfg.services, { credentials: "omit" }).then(function (response) {
      if (!response.ok) throw new Error("services");
      return response.json();
    }).then(function (data) {
      renderList(data.services || []);
    }).catch(function () {
      listLoaded = false;
      listEl.hidden = false;
      listEl.textContent = (cfg.i18n && cfg.i18n.unavailable) || "";
    });
  }

  function metaLine(label, value) {
    if (!label || !value) return null;
    var line = document.createElement("span");
    line.className = "gdpr-cs__meta";
    line.textContent = label + ": " + value;
    return line;
  }

  function renderList(services) {
    var groups = { necessary: [], preferences: [], analytics: [], marketing: [] };
    var labels = cfg.i18n || {};
    services.forEach(function (service) {
      if (groups[service.category]) groups[service.category].push(service);
    });
    var any = false;
    Object.keys(groups).forEach(function (cat) {
      var body = root.querySelector('[data-acc="' + cat + '"]');
      var acc = body ? body.closest("details") : null;
      if (!body || !acc) return;
      body.textContent = "";
      if (!groups[cat].length) {
        acc.hidden = true;
        return;
      }
      any = true;
      acc.hidden = false;
      var ul = document.createElement("ul");
      groups[cat].forEach(function (service) {
        var rows = service.cookies && service.cookies.length ? service.cookies : [service];
        rows.forEach(function (row) {
          var li = document.createElement("li");
          var strong = document.createElement("strong");
          strong.textContent = row.name || service.name || "";
          li.appendChild(strong);
          [metaLine(labels.provider, service.provider), metaLine(labels.duration, row.duration || service.duration), metaLine(labels.purpose, row.purpose || service.purpose)].forEach(function (line) {
            if (line) li.appendChild(line);
          });
          ul.appendChild(li);
        });
      });
      body.appendChild(ul);
    });
    listEl.hidden = any;
    listEl.textContent = any ? "" : (labels.empty || "");
  }

  document.addEventListener("click", function (event) {
    var closer = event.target.closest("[data-gdpr-click]");
    if (closer) {
      event.preventDefault();
      var box = document.getElementById("gdpr-cs-click");
      if (box) box.hidden = true;
      return;
    }
    var target = event.target.closest("[data-gdpr-action], [data-gdpr-manage]");
    if (!target) return;
    if (target.hasAttribute("data-gdpr-manage")) {
      event.preventDefault();
      opener = target;
      openBanner("prefs");
      return;
    }
    var action = target.getAttribute("data-gdpr-action");
    if (action === "customize") {
      var notice = document.getElementById("gdpr-cs-click");
      if (notice) notice.hidden = true;
      openBanner("prefs");
      return;
    }
    if (action === "back") {
      show("main");
      focusPanel();
      return;
    }
    if (action === "accept" || action === "reject" || action === "save") {
      event.preventDefault();
      apply(action);
    }
  });

  document.addEventListener("keydown", function (event) {
    if (event.key !== "Escape") return;
    var notice = document.getElementById("gdpr-cs-click");
    if (notice && !notice.hidden && root.hidden) {
      notice.hidden = true;
      return;
    }
    if (root.hidden) return;
    var prefs = root.querySelector('[data-gdpr-panel="prefs"]');
    if (prefs && !prefs.hidden) {
      show("main");
      focusPanel();
      return;
    }
    apply("reject");
  });

  function categoryBlocked(category) {
    var current = window.__gdprCsState;
    if (!current || !current.c) return true;
    return !current.c[category];
  }

  function bindGuards() {
    var guards = cfg.guards;
    if (!guards || !guards.length) return;
    var notice = document.getElementById("gdpr-cs-click");
    var text = notice ? notice.querySelector(".gdpr-cs-click__text") : null;
    document.addEventListener("click", function (event) {
      if (event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
      var node = event.target && event.target.nodeType === 1 ? event.target : (event.target && event.target.parentElement);
      if (!node || !node.closest) return;
      if (node.closest("#gdpr-cs, #gdpr-cs-badge, #gdpr-cs-click, .gdpr-cs-manage, .gdpr-cs-noscript, .gdpr-cs-slot")) return;
      var names = [];
      var cats = [];
      var seen = {};
      var seenCat = {};
      var labels = {
        preferences: (cfg.i18n && cfg.i18n.preferences) || "Preferences",
        analytics: (cfg.i18n && cfg.i18n.analytics) || "Statistics",
        marketing: (cfg.i18n && cfg.i18n.marketing) || "Marketing"
      };
      var i;
      for (i = 0; i < guards.length; i++) {
        var guard = guards[i];
        if (!guard || guard.dead) continue;
        var hit = false;
        try {
          hit = !!node.closest(guard.selector);
        } catch (e) {
          guard.dead = true;
          continue;
        }
        if (!hit || !categoryBlocked(guard.category)) continue;
        if (guard.name && !seen[guard.name]) {
          seen[guard.name] = true;
          names.push(guard.name);
        }
        if (guard.category && !seenCat[guard.category]) {
          seenCat[guard.category] = true;
          cats.push(labels[guard.category] || guard.category);
        }
        if (names.length === 3) break;
      }
      if (!names.length) return;
      event.preventDefault();
      event.stopPropagation();
      if (!notice || !text) return;
      var template = (cfg.i18n && cfg.i18n.blocked) || "";
      text.textContent = template.replace("%1$s", names.join(", ")).replace("%2$s", cats.join(", ")).replace("%s", names.join(", "));
      notice.hidden = false;
      var review = notice.querySelector("[data-gdpr-action='customize']");
      if (review) review.focus();
    }, true);
  }

  function categoryLabel(category) {
    var labels = {
      preferences: (cfg.i18n && cfg.i18n.preferences) || "Preferences",
      analytics: (cfg.i18n && cfg.i18n.analytics) || "Statistics",
      marketing: (cfg.i18n && cfg.i18n.marketing) || "Marketing"
    };
    return labels[category] || category;
  }

  function placeFrames() {
    var guards = cfg.frames;
    var previous = document.querySelectorAll(".gdpr-cs-slot");
    var p;
    for (p = 0; p < previous.length; p++) {
      if (previous[p].parentNode) previous[p].parentNode.removeChild(previous[p]);
    }
    var held = document.querySelectorAll("[data-gdpr-slot-host]");
    for (p = 0; p < held.length; p++) {
      held[p].style.position = held[p].getAttribute("data-gdpr-slot-host") || "";
      held[p].removeAttribute("data-gdpr-slot-host");
    }
    if (!guards || !guards.length) return;
    var groups = [];
    var g;
    for (g = 0; g < guards.length; g++) {
      var guard = guards[g];
      if (!guard || guard.dead || !categoryBlocked(guard.category)) continue;
      var nodes;
      try {
        nodes = document.querySelectorAll(guard.selector);
      } catch (e) {
        guard.dead = true;
        continue;
      }
      var n;
      var count = Math.min(nodes.length, 8);
      for (n = 0; n < count; n++) {
        var el = nodes[n];
        if (!el || el.closest("#gdpr-cs, #gdpr-cs-click, .gdpr-cs-slot")) continue;
        var host = el.tagName === "IFRAME" ? el.parentElement : el;
        if (!host || host.closest("#gdpr-cs, #gdpr-cs-click")) continue;
        var frame = el.tagName === "IFRAME" ? el : null;
        var group = null;
        var h;
        for (h = 0; h < groups.length; h++) {
          if (groups[h].host === host) group = groups[h];
        }
        if (!group) {
          group = { host: host, frame: frame, names: [], cats: [], seen: {}, seenCat: {} };
          groups.push(group);
        } else if (frame && !group.frame) {
          group.frame = frame;
        }
        if (guard.name && !group.seen[guard.name] && group.names.length < 3) {
          group.seen[guard.name] = true;
          group.names.push(guard.name);
        }
        if (guard.category && !group.seenCat[guard.category]) {
          group.seenCat[guard.category] = true;
          group.cats.push(categoryLabel(guard.category));
        }
      }
    }
    var template = (cfg.i18n && cfg.i18n.slot) || "";
    for (g = 0; g < groups.length; g++) {
      group = groups[g];
      if (!group.names.length) continue;
      var host = group.host;
      var slot = document.createElement("div");
      slot.className = "gdpr-cs-slot";
      slot.setAttribute("role", "status");
      var text = document.createElement("p");
      text.textContent = template.replace("%1$s", group.names.join(", ")).replace("%2$s", group.cats.join(", "));
      var button = document.createElement("button");
      button.type = "button";
      button.className = "gdpr-cs__btn";
      button.setAttribute("data-gdpr-action", "customize");
      button.textContent = (cfg.i18n && cfg.i18n.review) || "Review preferences";
      slot.appendChild(text);
      slot.appendChild(button);
      if (!host.hasAttribute("data-gdpr-slot-host")) {
        host.setAttribute("data-gdpr-slot-host", host.style.position);
        if (window.getComputedStyle(host).position === "static") host.style.position = "relative";
      }
      var frame = group.frame;
      var before = frame && frame.parentNode === host ? frame : host.firstChild;
      host.insertBefore(slot, before);
      if (frame && frame.parentNode === host) coverFrame(slot, frame, host);
      else if (host.getBoundingClientRect().height < 48) slot.classList.add("gdpr-cs-slot--flow");
    }
  }

  function coverFrame(slot, frame, host) {
    var frameBox = frame.getBoundingClientRect();
    var hostBox = host.getBoundingClientRect();
    if (frameBox.height < 48) {
      if (hostBox.height >= 48) {
        slot.style.top = "0";
        slot.style.left = "0";
        slot.style.right = "0";
        slot.style.bottom = "0";
        return;
      }
      slot.classList.add("gdpr-cs-slot--flow");
      return;
    }
    slot.style.top = (frameBox.top - hostBox.top) + "px";
    slot.style.left = (frameBox.left - hostBox.left) + "px";
    slot.style.right = "auto";
    slot.style.bottom = "auto";
    slot.style.width = frameBox.width + "px";
    slot.style.height = frameBox.height + "px";
  }

  function watchFrames() {
    if (!cfg.frames || !cfg.frames.length || !window.MutationObserver || !document.documentElement) return;
    var queued = false;
    var observer = new MutationObserver(function (records) {
      var hit = false;
      var i, j, node, added;
      for (i = 0; i < records.length && !hit; i++) {
        added = records[i].addedNodes;
        for (j = 0; j < added.length; j++) {
          node = added[j];
          if (!node || node.nodeType !== 1) continue;
          if (node.tagName === "IFRAME" || (node.getElementsByTagName && node.getElementsByTagName("iframe").length)) {
            hit = true;
          }
        }
      }
      if (!hit || queued) return;
      queued = true;
      requestAnimationFrame(function () {
        queued = false;
        placeFrames();
      });
    });
    observer.observe(document.documentElement, { childList: true, subtree: true });
  }

  var state = readState();
  window.__gdprCsState = state;
  bindGuards();
  placeFrames();
  watchFrames();
  if (!state) {
    openBanner("main");
  } else {
    unlock(state.c);
    if (badge) badge.hidden = false;
  }
})();
