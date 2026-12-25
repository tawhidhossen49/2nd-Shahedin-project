/* =========================================================
   product-reviews.js
   ---------------------------------------------------------
   Runs on product-detail.html. Shows the reviews the admin
   wrote and published for this product. Buyers cannot write
   product reviews, so the section stays hidden until there is
   at least one published review. The server only ever sends
   published reviews to visitors (policies.php).
   ========================================================= */
(function () {
  "use strict";

  function escapeHtml(str) {
    return (str == null ? "" : String(str)).replace(/[&<>"']/g, (m) => ({ "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#39;" }[m]));
  }

  function stars(rating) {
    const full = Math.max(0, Math.min(5, Math.round(Number(rating) || 0)));
    return "★".repeat(full) + "☆".repeat(5 - full);
  }

  async function init() {
    const product = window.SHAHEDIN_CURRENT_PRODUCT;
    const wrap = document.querySelector("[data-mount='product-reviews-wrap']");
    const list = document.querySelector("[data-mount='product-reviews']");
    if (!product || !product.dbId || !wrap || !list) return;
    if (!(window.ShahedinAuth && window.ShahedinAuth.configured())) return;

    const { data, error } = await window.ShahedinAuth.client()
      .from("product_reviews")
      .select("student_name, rating, review_text, created_at")
      .eq("product_id", product.dbId)
      .eq("is_approved", true)
      .order("created_at", { ascending: false });
    if (error || !data || !data.length) return; // nothing to show: keep the section hidden

    list.innerHTML = data
      .map(
        (r) => `
      <div class="t-card" style="max-width:none; margin-bottom:14px;">
        <p class="t-quote" style="color:var(--accent-2); font-size:.85rem; letter-spacing:1px; font-style:normal;">${stars(r.rating)}</p>
        <p class="t-quote">"${escapeHtml(r.review_text)}"</p>
        <div class="t-person"><div class="t-avatar">${escapeHtml((r.student_name || "?").slice(0, 1))}</div><div><div class="t-name">${escapeHtml(r.student_name)}</div><div class="t-role">ক্রেতা</div></div></div>
      </div>`
      )
      .join("");
    wrap.hidden = false;
  }

  document.addEventListener("product-mounted", init);
})();
