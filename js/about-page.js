/* =========================================================
   about-page.js
   ---------------------------------------------------------
   The About page (about.html). Its content is saved by the
   admin panel (Admin -> About page) as home_content
   "about_page"; any field not saved yet falls back to
   js/about-defaults.js.

   The page arrives with the whole biography already in the
   HTML (built from the same render functions below by
   tools/build-about.js), so search engines and AI tools that
   never run scripts still read all of it. This script then
   swaps in what the admin saved, changing only what differs,
   so nothing flickers:
     · [data-ab-text="field"]   text
     · [data-ab-href="field"]   link (safe addresses only)
     · [data-ab-img] / [data-ab-alt]   the portrait
     · [data-ab-list="field"]   a list, redrawn only when its
                                data-ab-sig fingerprint changes
     · the structured data (schema.org Person, FAQ), the tab
       title and the description, for search engines.
   Elements with .reveal are never replaced, only their
   contents, so main.js's scroll reveal keeps working.

   Also loadable in Node (module.exports) for the build step.
   ========================================================= */
(function (root) {
  "use strict";

  const PAGE_URL = "https://www.shahedin.com/about";
  const CACHE_KEY = "about-page-cache";

  function esc(str) {
    return (str == null ? "" : String(str)).replace(/[&<>"']/g, (m) => ({ "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#39;" }[m]));
  }

  /* Short fingerprint of a value, so a list is only redrawn when it really
     changed (comparing innerHTML is unreliable: browsers re-serialise it). */
  function sig(value) {
    const s = JSON.stringify(value === undefined ? null : value);
    let h = 5381;
    for (let i = 0; i < s.length; i++) h = ((h << 5) + h + s.charCodeAt(i)) | 0;
    return (h >>> 0).toString(36);
  }

  /* Saved values win; anything missing, or of the wrong kind, uses the default. */
  function merge(defaults, saved) {
    const out = {};
    const s = saved && typeof saved === "object" ? saved : {};
    Object.keys(defaults).forEach((k) => {
      const d = defaults[k];
      const v = s[k];
      if (Array.isArray(d)) out[k] = Array.isArray(v) ? v : d;
      else out[k] = typeof v === "string" ? v : d;
    });
    if (!out.name.trim()) out.name = defaults.name; // the page is about someone
    return out;
  }

  // Search engines need full addresses; a photo stored as /assets/... gets the site in front.
  function absUrl(v) {
    const s = String(v || "").trim();
    if (/^https?:\/\//i.test(s)) return s;
    return /^\/(?!\/)/.test(s) ? "https://www.shahedin.com" + s : "";
  }

  /* Only addresses that cannot run script: /path, #anchor, http(s), mailto, tel. */
  function safeHref(v) {
    const s = String(v || "").trim();
    return /^(https?:\/\/|mailto:|tel:|\/(?!\/)|#)/i.test(s) ? s : "";
  }

  // Paragraph breaks typed as blank lines inside one box become paragraphs too.
  function paragraphs(list) {
    return (list || [])
      .flatMap((p) => String(p || "").split(/\n\s*\n/))
      .map((p) => p.trim())
      .filter(Boolean);
  }

  const BN = (s) => String(s).replace(/[0-9]/g, (n) => "০১২৩৪৫৬৭৮৯"[n]);
  const clean = (list, keys) => (list || []).filter((x) => x && keys.some((k) => String(x[k] || "").trim()));

  /* ---------- list renderers: data -> inner HTML ---------- */
  const LISTS = {
    facts: (d) =>
      clean(d.facts, ["label", "value"])
        .map((f) => `<div class="ab-fact"><dt>${esc(f.label)}</dt><dd>${esc(f.value)}</dd></div>`)
        .join(""),

    // The pull quote sits after the second paragraph (or last, if there are fewer).
    story: (d) => {
      const ps = paragraphs(d.story);
      const quote = String(d.quote || "").trim();
      const at = Math.min(2, ps.length);
      return ps
        .map((p, i) => (i === at && quote ? pull(quote) : "") + `<p>${esc(p)}</p>`)
        .join("") + (ps.length <= at && quote ? pull(quote) : "");
    },

    journey: (d) =>
      clean(d.journey, ["year", "title", "text"])
        .map(
          (s) => `<li class="ab-step"><span class="ab-step-dot" aria-hidden="true"></span><span class="ab-step-year">${esc(s.year)}</span><div class="ab-step-body">${
            s.title ? `<h3>${esc(s.title)}</h3>` : ""
          }${s.text ? `<p>${esc(s.text)}</p>` : ""}</div></li>`
        )
        .join(""),

    work: (d) =>
      clean(d.work, ["title", "text"])
        .map(
          (w, i) => `<li class="ab-area"><span class="ab-area-num" aria-hidden="true">${BN(String(i + 1).padStart(2, "0"))}</span>${
            w.title ? `<h3>${esc(w.title)}</h3>` : ""
          }${w.text ? `<p>${esc(w.text)}</p>` : ""}</li>`
        )
        .join(""),

    /* The moving band of topics under the hero. The words are drawn twice so
       the loop is seamless; the copy is hidden from screen readers. */
    marquee: (d) => {
      const words = clean(d.work, ["title"]).map((w) => String(w.title).trim());
      if (!words.length) return "";
      // At least 8 words per run, so even one topic fills a wide screen.
      let seq = words;
      while (seq.length < 8) seq = seq.concat(words);
      const run = (hidden) =>
        `<span class="ab-band-run"${hidden ? ' aria-hidden="true"' : ""}>${seq
          .map((w, i) => `<span class="ab-band-word${i % 2 ? " is-outline" : ""}">${esc(w)}</span><span class="ab-band-sep" aria-hidden="true"></span>`)
          .join("")}</span>`;
      return run(false) + run(true);
    },

    faq: (d) =>
      clean(d.faq, ["q", "a"])
        .map(
          (f, i) => `<details class="ab-qa"${i === 0 ? " open" : ""}><summary><h3>${esc(f.q)}</h3><span class="ab-qa-icon" aria-hidden="true"></span></summary><div class="ab-qa-body">${paragraphs([f.a])
            .map((p) => `<p>${esc(p)}</p>`)
            .join("")}</div></details>`
        )
        .join(""),
  };

  // The story list also carries the pull quote, so both feed its fingerprint.
  function listSig(key, d) {
    if (key === "marquee") return sig(["m", d.work]);
    return sig(key === "story" ? [d.story, d.quote] : d[key]);
  }

  function pull(quote) {
    return `<blockquote class="ab-pull"><p>${esc(quote)}</p></blockquote>`;
  }

  // Which field decides whether a whole section shows at all: a list, or a text.
  const SECTION_FIELD = { story: "story", journey: "journey", work: "work", marquee: "work", faq: "faq", mission: "mission" };
  function sectionEmpty(name, d) {
    const k = SECTION_FIELD[name];
    if (!k) return false;
    return LISTS[k] ? !LISTS[k](d) : !String(d[k] || "").trim();
  }

  /* ---------- structured data for search engines and AI tools ---------- */
  function isRealProfile(url) {
    // "https://instagram.com" with no account path is a placeholder, not a profile.
    try { const u = new URL(url); return /^https?:$/.test(u.protocol) && u.pathname.replace(/\/+$/, "").length > 0; } catch (e) { return false; }
  }

  function jsonLd(d, social) {
    const names = String(d.alternate_names || "").split(/[,،]/).map((s) => s.trim()).filter(Boolean);
    const sameAs = Object.keys(social || {})
      .filter((k) => !/_label$/.test(k))
      .map((k) => String(social[k] || "").trim())
      .filter(isRealProfile);
    const person = {
      "@type": "Person",
      "@id": PAGE_URL + "#person",
      name: d.name,
      url: PAGE_URL,
      description: d.seo_description || undefined,
      jobTitle: d.job_title || undefined,
      image: absUrl(d.image_url) || undefined,
      alternateName: names.length ? names : undefined,
      birthPlace: d.birth_place ? { "@type": "Place", name: d.birth_place } : undefined,
      alumniOf: d.education ? { "@type": "CollegeOrUniversity", name: d.education } : undefined,
      worksFor: d.works_for ? { "@type": "Organization", name: d.works_for } : undefined,
      knowsAbout: clean(d.work, ["title"]).map((w) => w.title),
      sameAs: sameAs.length ? sameAs : undefined,
    };
    const graph = [
      {
        "@type": "ProfilePage",
        "@id": PAGE_URL + "#page",
        url: PAGE_URL,
        name: d.seo_title || d.name,
        description: d.seo_description || undefined,
        inLanguage: "bn",
        isPartOf: { "@type": "WebSite", name: "Shahedin", url: "https://www.shahedin.com/" },
        mainEntity: { "@id": PAGE_URL + "#person" },
      },
      person,
    ];
    const faq = clean(d.faq, ["q", "a"]).filter((f) => f.q && f.a);
    if (faq.length) {
      graph.push({
        "@type": "FAQPage",
        "@id": PAGE_URL + "#faq",
        mainEntity: faq.map((f) => ({ "@type": "Question", name: f.q, acceptedAnswer: { "@type": "Answer", text: f.a } })),
      });
    }
    // "<" escaped so no saved text can close the <script> it sits in.
    return JSON.stringify({ "@context": "https://schema.org", "@graph": graph }, null, 1).replace(/</g, "\\u003c");
  }

  const api = { esc, sig, merge, safeHref, absUrl, LISTS, sectionEmpty, listSig, jsonLd, PAGE_URL };
  if (typeof module !== "undefined" && module.exports) module.exports = api;
  if (!root || !root.document) return;
  root.ShahedinAbout = api;

  /* ================= in the browser ================= */
  const doc = root.document;
  const DEFAULTS = root.SHAHEDIN_ABOUT_DEFAULTS;
  if (!DEFAULTS || !doc.querySelector("[data-about-page]")) return;

  let current = null;
  let social = null;

  function setMeta(selector, attr, value) {
    const el = doc.querySelector(selector);
    if (el && value && el.getAttribute(attr) !== value) el.setAttribute(attr, value);
  }

  function apply(d) {
    current = d;
    doc.querySelectorAll("[data-ab-text]").forEach((el) => {
      const v = String(d[el.getAttribute("data-ab-text")] || "").trim();
      if (el.textContent !== v) el.textContent = v;
      el.hidden = !v;
    });
    doc.querySelectorAll("[data-ab-href]").forEach((el) => {
      const v = safeHref(d[el.getAttribute("data-ab-href")]);
      if (v && el.getAttribute("href") !== v) el.setAttribute("href", v);
      el.hidden = !v || !el.textContent.trim(); // a button needs both a label and a safe address
    });
    doc.querySelectorAll("[data-ab-img]").forEach((el) => {
      const v = String(d[el.getAttribute("data-ab-img")] || "").trim();
      if (v && el.getAttribute("src") !== v) el.setAttribute("src", v);
      if (!el.hasAttribute("data-ab-alt")) return; // a decorative copy keeps alt=""
      const alt = String(d[el.getAttribute("data-ab-alt")] || d.name || "").trim();
      if (el.getAttribute("alt") !== alt) el.setAttribute("alt", alt);
    });
    doc.querySelectorAll("[data-ab-list]").forEach((el) => {
      const key = el.getAttribute("data-ab-list");
      const fp = listSig(key, d);
      if (el.getAttribute("data-ab-sig") !== fp) {
        el.innerHTML = LISTS[key](d);
        el.setAttribute("data-ab-sig", fp);
      }
      el.hidden = !el.innerHTML.trim(); // an emptied list leaves no bare rule or gap behind
    });
    doc.querySelectorAll("[data-ab-section]").forEach((el) => {
      el.hidden = sectionEmpty(el.getAttribute("data-ab-section"), d);
    });

    if (d.seo_title && doc.title !== d.seo_title) doc.title = d.seo_title;
    setMeta('meta[name="description"]', "content", d.seo_description);
    setMeta('meta[property="og:title"]', "content", d.seo_title);
    setMeta('meta[property="og:description"]', "content", d.seo_description);
    setMeta('meta[property="og:image"]', "content", absUrl(d.image_url));
    writeJsonLd();
    fitName();
  }

  /* The name is set huge on purpose, which suits one short word. A longer
     name (a full name, or the page run through Google Translate) is made
     smaller step by step until it fits in two lines and no word runs past
     its column. A short name is never touched. */
  const nameEl = doc.querySelector(".ab-name");
  const nameBox = nameEl && nameEl.closest(".ab-hero-copy");
  function fitName() {
    if (!nameEl || !nameBox) return;
    nameBox.style.removeProperty("--ab-name-fit");
    if (!nameBox.clientWidth) return;
    const lines = () => Math.round(nameEl.getBoundingClientRect().height / (parseFloat(root.getComputedStyle(nameEl).lineHeight) || 1));
    const overflows = () => nameEl.scrollWidth > nameEl.clientWidth + 1;
    let size = parseFloat(root.getComputedStyle(nameEl).fontSize);
    const full = size;
    // A name that wraps is a long one: it reads better well below the one-word size.
    if (lines() > 1) { size = full * 0.6; nameBox.style.setProperty("--ab-name-fit", size.toFixed(1) + "px"); }
    for (let i = 0; i < 40 && size > 36 && (lines() > 2 || overflows()); i++) {
      size = Math.max(36, size * 0.94);
      nameBox.style.setProperty("--ab-name-fit", size.toFixed(1) + "px");
    }
  }

  /* The hero is drawn for a cut-out portrait (see-through background), which
     floats and fades into the page. A normal photo has its own background, and
     fading its edges just looks like a blurry box, so it gets a clean frame
     instead. A small copy of the image is checked for see-through corners. */
  const hero = doc.querySelector(".ab-hero");
  const heroImg = hero && hero.querySelector(".ab-portrait img");
  function sortPortrait() {
    const src = heroImg && (heroImg.currentSrc || heroImg.src);
    if (!src) return;
    const probe = new root.Image();
    probe.crossOrigin = "anonymous";
    probe.onload = () => {
      let cutout = true;
      try {
        const c = doc.createElement("canvas");
        c.width = c.height = 24;
        const g = c.getContext("2d");
        g.drawImage(probe, 0, 0, 24, 24);
        const px = g.getImageData(0, 0, 24, 24).data;
        const alpha = (x, y) => px[(y * 24 + x) * 4 + 3];
        cutout = [alpha(0, 0), alpha(23, 0), alpha(12, 0), alpha(0, 8), alpha(23, 8)].some((a) => a < 200);
      } catch (e) { /* the image's host refuses the check: keep the cut-out look */ }
      if ((heroImg.currentSrc || heroImg.src) === src) hero.classList.toggle("ab-hero--photo", !cutout);
    };
    probe.src = src;
  }
  if (heroImg) { heroImg.addEventListener("load", sortPortrait); if (heroImg.complete) sortPortrait(); }
  if (nameEl) {
    let fitQueued = false;
    const askFit = () => { if (!fitQueued) { fitQueued = true; root.requestAnimationFrame(() => { fitQueued = false; fitName(); }); } };
    root.addEventListener("resize", askFit);
    if (doc.fonts && doc.fonts.ready) doc.fonts.ready.then(askFit);
    new MutationObserver(askFit).observe(nameEl, { childList: true, characterData: true, subtree: true });
    fitName();
  }

  function writeJsonLd() {
    const el = doc.getElementById("ab-jsonld");
    if (!el || !current || !social) return; // until the links arrive, the baked copy stays
    const next = jsonLd(current, social);
    if (el.textContent !== next) el.textContent = next;
  }

  doc.addEventListener("sitesettings-ready", (e) => {
    social = (e.detail && e.detail.social) || null;
    writeJsonLd();
  });

  /* ---------- motion ---------- */
  const reduce = root.matchMedia && root.matchMedia("(prefers-reduced-motion: reduce)").matches;
  // Journey: the line fills red as you read down, and each year lights up as the line reaches it.
  const line = doc.querySelector(".ab-timeline");
  const track = line && line.closest(".ab-track");
  const route = track && track.querySelector(".ab-route");
  // The route: from the top, through every dot, to the bottom; each stretch
  // between two dots swings out to alternate sides, so the line waves.
  const drawRoute = () => {
    if (!route) return;
    const box = track.getBoundingClientRect();
    const dots = [...line.querySelectorAll(".ab-step-dot")].map((el) => {
      const r = el.getBoundingClientRect();
      return [r.left + r.width / 2 - box.left, r.top + r.height / 2 - box.top];
    });
    if (!dots.length || !box.height) { track.classList.remove("has-route"); return; }
    const swing = parseFloat(root.getComputedStyle(track).getPropertyValue("--ab-wave")) || 0;
    const lb = line.getBoundingClientRect();
    const x = dots[0][0];
    const pts = [[x, lb.top - box.top], ...dots, [x, lb.bottom - box.top]];
    let d = `M${pts[0][0].toFixed(1)} ${pts[0][1].toFixed(1)}`;
    for (let i = 1; i < pts.length; i++) {
      const [x0, y0] = pts[i - 1], [x1, y1] = pts[i];
      const h = y1 - y0;
      const a = (i % 2 ? 1 : -1) * swing * Math.min(1, h / 240); // short stretches swing less
      d += ` C${(x0 + a).toFixed(1)} ${(y0 + h / 4).toFixed(1)} ${(x1 + a).toFixed(1)} ${(y1 - h / 4).toFixed(1)} ${x1.toFixed(1)} ${y1.toFixed(1)}`;
    }
    route.querySelectorAll("path").forEach((p) => p.setAttribute("d", d));
    track.classList.add("has-route");
  };
  if (line) {
    let queued = false;
    const update = () => {
      queued = false;
      const r = line.getBoundingClientRect();
      const mark = root.innerHeight * 0.62;
      const p = Math.max(0, Math.min(1, (mark - r.top) / Math.max(1, r.height)));
      line.style.setProperty("--p", p.toFixed(4));
      if (route) {
        const top = r.top - track.getBoundingClientRect().top;
        route.querySelector(".ab-route-cut").setAttribute("height", Math.max(0, top + p * r.height).toFixed(1));
      }
      line.querySelectorAll(".ab-step").forEach((step) => {
        step.classList.toggle("is-lit", step.getBoundingClientRect().top < mark);
      });
    };
    const ask = () => { if (!queued) { queued = true; root.requestAnimationFrame(update); } };
    root.addEventListener("scroll", ask, { passive: true });
    root.addEventListener("resize", ask);
    new MutationObserver(() => { drawRoute(); ask(); }).observe(line, { childList: true });
    // Redraw the wave whenever the layout under it moves (fonts, resize, edits).
    if (route && root.ResizeObserver) new root.ResizeObserver(() => { drawRoute(); ask(); }).observe(line);
    drawRoute();
    update();
  }

  // Last visit's saved version first, so a returning visitor sees no change at all.
  try {
    const cached = JSON.parse(root.localStorage.getItem(CACHE_KEY) || "null");
    if (cached) apply(merge(DEFAULTS, cached));
  } catch (e) { /* private mode or a broken cache: the baked page stands */ }

  (async function load() {
    try {
      if (!root.supabase || !root.SUPABASE_URL) return;
      const c = root.supabase.createClient(root.SUPABASE_URL, root.SUPABASE_ANON_KEY);
      const { data, error } = await c.from("home_content").select("value").eq("key", "about_page").maybeSingle();
      if (error) return; // keep what is showing
      const saved = data && data.value ? data.value : null;
      apply(merge(DEFAULTS, saved));
      try {
        if (saved) root.localStorage.setItem(CACHE_KEY, JSON.stringify(saved));
        else root.localStorage.removeItem(CACHE_KEY);
      } catch (e) { /* storage full or blocked */ }
    } catch (e) {
      // never break the page over its content
    }
  })();
})(typeof window !== "undefined" ? window : null);
