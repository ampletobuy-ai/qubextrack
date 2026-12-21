/* QubexTrack website: header menu, log in window, price switch and contact form choice. */
(function () {
  "use strict";
  var $ = function (s, r) { return (r || document).querySelector(s); };
  var $$ = function (s) { return Array.prototype.slice.call(document.querySelectorAll(s)); };

  /* Header */
  document.documentElement.classList.add("js");
  var nav = $(".site-nav"), menu = $(".menu-button"), products = $(".products > .link-button"), panel = $(".products-panel");
  function showProducts(on) { panel.hidden = !on; products.setAttribute("aria-expanded", String(on)); }
  function showMenu(on) { nav.classList.toggle("open", on); menu.setAttribute("aria-expanded", String(on)); menu.textContent = on ? "Close" : "Menu"; if (!on) showProducts(false); }
  showProducts(false);
  products.addEventListener("click", function () { showProducts(panel.hidden); });
  menu.addEventListener("click", function () { showMenu(!nav.classList.contains("open")); });
  document.addEventListener("click", function (e) { if (!e.target.closest(".site-header")) showMenu(false); else if (!e.target.closest(".products") && !menu.offsetParent) showProducts(false); });
  document.addEventListener("keydown", function (e) {
    if (e.key !== "Escape" || $(".login-box").open) return;
    if (!panel.hidden) { showProducts(false); products.focus(); } else if (nav.classList.contains("open")) { showMenu(false); menu.focus(); }
  });

  /* Greetings on the homepage, by date in India: Christmas 20 to 26 December, New Year 30 December to 2 January.
     To see one early, open index.html?season=xmas or index.html?season=newyear */
  var india = new Date(Date.now() + 330 * 60000), month = india.getUTCMonth(), day = india.getUTCDate();
  var season = new URLSearchParams(location.search).get("season");
  if (!season && month === 11 && day >= 20 && day <= 26) season = "xmas";
  if (!season && ((month === 11 && day >= 30) || (month === 0 && day <= 2))) season = "newyear";
  if (season === "xmas" || season === "newyear") {
    $$("[data-new-year]").forEach(function (y) { y.textContent = india.getUTCFullYear() + (month > 5 ? 1 : 0); });
    $$("[data-season~='" + season + "']").forEach(function (x) { x.removeAttribute("hidden"); });
  }

  /* Log in: on a test domain such as ampletobuy.com, open that domain's own apps */
  var box = $(".login-box"), host = location.hostname.replace(/^www\./i, "");
  if (host.indexOf(".") > 0 && !/^[\d.]+$/.test(host) && host !== "qubextrack.com") {
    $$(".login-box a, a[href^='https://hospital.qubextrack.com']").forEach(function (a) { a.href = a.href.replace("qubextrack.com", host); });
  }
  $$(".login").forEach(function (a) {
    a.addEventListener("click", function (e) { if (!box.showModal) return; e.preventDefault(); showMenu(false); box.showModal(); });
  });
  $(".login-close").addEventListener("click", function () { box.close(); });
  box.addEventListener("click", function (e) { if (e.target === box) box.close(); });

  /* Pricing page: monthly or yearly */
  $$(".period").forEach(function (b) {
    b.addEventListener("click", function () {
      $$(".period").forEach(function (x) { x.setAttribute("aria-pressed", String(x === b)); });
      $$("[data-monthly]").forEach(function (p) { p.textContent = p.getAttribute("data-" + b.getAttribute("data-period")); });
    });
  });

  /* Contact page: contact.html?help=Free+Trial picks that choice in the form */
  var help = $("#help"), want = new URLSearchParams(location.search).get("help");
  if (help && want) { Array.prototype.forEach.call(help.options, function (o) { if (o.value === want) help.value = want; }); }
})();
