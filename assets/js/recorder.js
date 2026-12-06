(function () {
  "use strict";
  var cfg = window.gdprCsRec;
  if (!cfg || !cfg.url || !cfg.token) return;
  var stopKey = "gdprCsRecStop";
  var mark = String(cfg.until || "");
  try {
    if (mark && sessionStorage.getItem(stopKey) === mark) return;
  } catch (e) {}
  var seen = Object.create(null);
  var queue = { cookies: [], urls: [] };
  var timer = 0;
  var stopped = false;

  function rememberStop() {
    stopped = true;
    try { sessionStorage.setItem(stopKey, mark); } catch (e) {}
  }

  function external(raw) {
    try {
      var url = new URL(raw, location.href);
      if (url.protocol !== "https:" && url.protocol !== "http:") return "";
      if (url.host === location.host) return "";
      return url.origin + url.pathname;
    } catch (e) {
      return "";
    }
  }

  function schedule() {
    if (stopped || timer) return;
    timer = setTimeout(flush, 1200);
  }

  function addUrl(raw, type) {
    if (stopped || queue.urls.length >= 30) return;
    var path = external(raw);
    if (!path) return;
    var id = type + " " + path;
    if (seen[id]) return;
    seen[id] = 1;
    queue.urls.push({ type: type, url: path });
    schedule();
  }

  function addCookies() {
    if (stopped) return;
    var parts = document.cookie ? document.cookie.split(";") : [];
    var i, name;
    for (i = 0; i < parts.length && queue.cookies.length < 40; i++) {
      name = parts[i].split("=")[0].replace(/^\s+/, "");
      if (!name || seen["c " + name]) continue;
      seen["c " + name] = 1;
      queue.cookies.push(name);
      schedule();
    }
  }

  function fromDom() {
    var nodes = document.querySelectorAll("script[src],script[data-consent-src],iframe[src],iframe[data-consent-src]");
    var i, node, type, src;
    for (i = 0; i < nodes.length; i++) {
      node = nodes[i];
      type = node.tagName === "IFRAME" ? "iframe" : "script";
      src = node.getAttribute("src") || node.getAttribute("data-consent-src") || "";
      addUrl(src, type);
    }
  }

  function fromEntry(entry) {
    var kind = entry.initiatorType;
    if (kind === "script") addUrl(entry.name, "script");
    else if (kind === "iframe") addUrl(entry.name, "iframe");
    else if (kind === "beacon" || kind === "fetch" || kind === "xmlhttprequest") addUrl(entry.name, "script");
  }

  function flush() {
    timer = 0;
    if (stopped || (!queue.cookies.length && !queue.urls.length)) return;
    var body = JSON.stringify({
      token: cfg.token,
      page: location.origin + location.pathname,
      cookies: queue.cookies.splice(0, 40),
      urls: queue.urls.splice(0, 30)
    });
    fetch(cfg.url, {
      method: "POST",
      credentials: "same-origin",
      keepalive: true,
      headers: { "Content-Type": "application/json" },
      body: body
    }).then(function (response) {
      if (response.status === 429) return;
      return response.json().then(function (data) {
        if (!response.ok || !data || data.accept === false) rememberStop();
      });
    }).catch(function () {});
  }

  fromDom();
  addCookies();
  if (window.PerformanceObserver) {
    try {
      var observer = new PerformanceObserver(function (list) {
        var entries = list.getEntries();
        var i;
        for (i = 0; i < entries.length; i++) fromEntry(entries[i]);
      });
      observer.observe({ type: "resource", buffered: true });
    } catch (e) {}
  }
  setTimeout(addCookies, 2500);
  setTimeout(addCookies, 8000);
  window.addEventListener("pagehide", function () {
    addCookies();
    if (timer) clearTimeout(timer);
    flush();
  });
})();
