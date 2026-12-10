// Owner's dashboard (2026-12-10). Plain script, no build step: served as-is from /admin/.
// Reads the base data (data/units.json, data/config.json) + the live overrides (api/data.php),
// lets the owner edit price / status (and the area of the shops) + the contact numbers, and saves everything
// in one go through api/admin.php. The public site lays the same overrides over its data on every visit.
(() => {
  const $ = (s) => document.querySelector(s);
  const API = "../api/admin.php";
  const STATUS_AR = { available: "متاحة", reserved: "محجوزة", sold: "مباعة" };
  const TYPE_AR = { SHOP: "محل + ميزانين", ANNEX: "ملحق" };
  const floorName = (f) => (f === "R" ? "الملحق (الروف)" : f === "G" ? "المحلات" : `الدور ${f}`);
  let csrf = "";

  async function api(action, body = {}) {
    const r = await fetch(API, {
      method: "POST", credentials: "same-origin",
      headers: { "Content-Type": "application/json", "X-CSRF": csrf },
      body: JSON.stringify({ action, ...body }),
    });
    let j = null;
    try { j = await r.json(); } catch { /* PHP not running */ }
    if (!j) throw new Error("السيرفر ما رد. تأكد إن الموقع مرفوع على الاستضافة (PHP).");
    if (!j.ok) { const e = new Error(j.error || "صار خطأ"); e.status = r.status; throw e; }
    if (j.csrf) csrf = j.csrf;
    return j;
  }
  const show = (id) => { for (const x of ["#loading", "#setupForm", "#loginForm", "#app"]) $(x).hidden = x !== id; $("#topActions").hidden = id !== "#app"; };
  function toast(msg, bad = false) {
    const t = $("#toast"); t.textContent = msg; t.classList.toggle("bad", bad); t.hidden = false;
    clearTimeout(toast.t); toast.t = setTimeout(() => (t.hidden = true), bad ? 6000 : 3000);
  }

  // ---------------- auth ----------------
  async function start() {
    try {
      const s = await api("state");
      if (s.setup) {
        $("#codeBox").hidden = !s.needCode; $("#sCode").required = !!s.needCode;
        show("#setupForm"); (s.needCode ? $("#sCode") : $("#sPw")).focus();
      }
      else if (!s.loggedIn) { show("#loginForm"); $("#lPw").focus(); }
      else await loadApp();
    } catch (e) { $("#loading").textContent = e.message; }
  }
  $("#setupForm").onsubmit = async (e) => {
    e.preventDefault(); $("#setupErr").textContent = "";
    if ($("#sPw").value !== $("#sPw2").value) { $("#setupErr").textContent = "كلمتين السر مو متطابقتين"; return; }
    try { await api("setup", { code: $("#sCode").value, password: $("#sPw").value }); await loadApp(); }
    catch (err) { $("#setupErr").textContent = err.message; }
  };
  $("#loginForm").onsubmit = async (e) => {
    e.preventDefault(); $("#loginErr").textContent = "";
    try { await api("login", { password: $("#lPw").value }); $("#lPw").value = ""; await loadApp(); }
    catch (err) { $("#loginErr").textContent = err.message; }
  };
  $("#btnOut").onclick = async () => {
    if (dirtyCount() && !confirm("فيه تغييرات ما انحفظت. تبغى تطلع بدون حفظ؟")) return;
    await api("logout").catch(() => {});
    location.reload();
  };
  $("#btnPw").onclick = () => { $("#pwForm").reset(); $("#pwErr").textContent = ""; $("#pwDlg").showModal(); };
  $("#pwForm").onsubmit = async (e) => {
    if (e.submitter?.value !== "ok") return;
    e.preventDefault(); $("#pwErr").textContent = "";
    if ($("#pNew").value !== $("#pNew2").value) { $("#pwErr").textContent = "كلمتين السر الجديدة مو متطابقتين"; return; }
    try { await api("password", { old: $("#pOld").value, new: $("#pNew").value }); $("#pwDlg").close(); toast("تغيّرت كلمة السر"); }
    catch (err) { $("#pwErr").textContent = err.message; }
  };

  // ---------------- data ----------------
  let units = [], saved = {}, cur = {}, savedContact = {}, selected = new Set();
  const nameOf = (u) => u.name || u.id;
  const snap = (u) => ({ status: u.status, price: u.price ?? null, ...(u.type === "SHOP" ? { area: u.area ?? null } : {}) });

  async function loadApp() {
    const get = (u) => fetch(u, { cache: "no-store" }).then((r) => r.json());
    const [data, config, live] = await Promise.all([get("../data/units.json"), get("../data/config.json"), get("../api/data.php").catch(() => ({}))]);
    units = data.units;
    for (const u of units) Object.assign(u, live.units?.[u.id] ?? {});
    saved = Object.fromEntries(units.map((u) => [u.id, snap(u)]));
    cur = structuredClone(saved);
    savedContact = { whatsapp: live.contact?.whatsapp ?? config.whatsapp ?? "", phone: live.contact?.phone ?? config.phone ?? "" };
    $("#cWa").value = savedContact.whatsapp; $("#cPh").value = savedContact.phone;
    $("#fFloor").length = 1; $("#fType").length = 1;
    for (const f of new Set(units.map((u) => u.floor))) $("#fFloor").add(new Option(floorName(f), f));
    for (const t of new Set(units.map((u) => u.type))) $("#fType").add(new Option(TYPE_AR[t] ?? `نموذج ${t}`, t));
    show("#app");
    render(); refresh();
  }

  function visible() {
    const f = $("#fFloor").value, t = $("#fType").value, s = $("#fStatus").value, q = $("#fSearch").value.trim();
    return units.filter((u) => (!f || String(u.floor) === f) && (!t || u.type === t) && (!s || cur[u.id].status === s)
      && (!q || nameOf(u).includes(q) || u.id.includes(q)));
  }

  function render() {
    const rows = visible().map((u) => {
      const c = cur[u.id], shop = u.type === "SHOP";
      const tr = document.createElement("tr");
      tr.dataset.id = u.id;
      tr.innerHTML = `<td><input type="checkbox" class="sel" ${selected.has(u.id) ? "checked" : ""} aria-label="تحديد" /></td>
        <td><span class="u-name">${nameOf(u)}</span></td>
        <td>${floorName(u.floor)}</td>
        <td>${TYPE_AR[u.type] ?? u.type}</td>
        <td class="area">${shop ? `<input type="number" lang="en" min="0" step="0.5" dir="ltr" data-k="area" value="${c.area ?? ""}" placeholder="—" />` : (u.area ?? "—")}</td>
        <td><input type="number" lang="en" min="0" step="1000" dir="ltr" data-k="price" value="${c.price ?? ""}" placeholder="—" /></td>
        <td><select data-k="status" class="st-${c.status}">${Object.entries(STATUS_AR).map(([k, v]) => `<option value="${k}" ${k === c.status ? "selected" : ""}>${v}</option>`).join("")}</select></td>`;
      tr.classList.toggle("dirty", rowDirty(u.id));
      return tr;
    });
    $("#rows").replaceChildren(...rows);
    $("#selAll").checked = rows.length > 0 && rows.every((r) => selected.has(r.dataset.id));
  }

  const num = (v) => (v === "" || v == null ? null : Number(v));
  const rowDirty = (id) => JSON.stringify(cur[id]) !== JSON.stringify(saved[id]);
  const contactDirty = () => $("#cWa").value.trim() !== savedContact.whatsapp || $("#cPh").value.trim() !== savedContact.phone;
  const dirtyCount = () => units.filter((u) => rowDirty(u.id)).length + (contactDirty() ? 1 : 0);

  function refresh() {
    const n = dirtyCount();
    $("#saveBar").hidden = n === 0;
    $("#dirtyN").textContent = `${n} تغيير ما انحفظ`;
    const by = { available: 0, reserved: 0, sold: 0 };
    for (const u of units) by[cur[u.id].status]++;
    $("#counts").innerHTML = Object.entries(by).map(([k, v]) => `<span style="background:var(--${k})">${STATUS_AR[k]} ${v}</span>`).join("");
    $("#bulk").hidden = selected.size === 0;
    $("#bulkN").textContent = `${selected.size} وحدة محددة`;
  }

  $("#rows").addEventListener("input", (e) => {
    const el = e.target, tr = el.closest("tr");
    if (!tr || !el.dataset.k) return;
    const id = tr.dataset.id, k = el.dataset.k;
    cur[id][k] = k === "status" ? el.value : num(el.value);
    if (k === "status") el.className = `st-${el.value}`;
    tr.classList.toggle("dirty", rowDirty(id));
    refresh();
  });
  $("#rows").addEventListener("change", (e) => {
    if (!e.target.classList.contains("sel")) return;
    const id = e.target.closest("tr").dataset.id;
    e.target.checked ? selected.add(id) : selected.delete(id);
    refresh();
  });
  $("#selAll").onchange = (e) => {
    for (const u of visible()) e.target.checked ? selected.add(u.id) : selected.delete(u.id);
    render(); refresh();
  };
  for (const id of ["#fFloor", "#fType", "#fStatus"]) $(id).onchange = render;
  $("#fSearch").oninput = render;
  for (const id of ["#cWa", "#cPh"]) $(id).oninput = refresh;

  $("#bApply").onclick = () => {
    const st = $("#bStatus").value, pr = $("#bPrice").value;
    if (!st && pr === "") { toast("اختر حالة أو اكتب سعر", true); return; }
    for (const id of selected) {
      if (st) cur[id].status = st;
      if (pr !== "") cur[id].price = num(pr);
    }
    $("#bStatus").value = ""; $("#bPrice").value = "";
    render(); refresh();
    toast("انطبق على الوحدات المحددة. لا تنسى تضغط حفظ");
  };
  $("#bClear").onclick = () => { selected.clear(); render(); refresh(); };

  $("#btnUndo").onclick = () => {
    if (!confirm("ترجع كل التغييرات اللي ما انحفظت؟")) return;
    cur = structuredClone(saved);
    $("#cWa").value = savedContact.whatsapp; $("#cPh").value = savedContact.phone;
    render(); refresh();
  };

  $("#btnSave").onclick = async () => {
    const b = $("#btnSave"); b.disabled = true; b.textContent = "جاري الحفظ…";
    const contact = { whatsapp: $("#cWa").value.trim(), phone: $("#cPh").value.trim() };
    try {
      await api("save", { data: { units: cur, contact } });
      saved = structuredClone(cur);
      savedContact = { whatsapp: contact.whatsapp.replace(/\D/g, ""), phone: contact.phone.replace(/[^\d+]/g, "") };
      $("#cWa").value = savedContact.whatsapp; $("#cPh").value = savedContact.phone;
      render(); refresh();
      toast("انحفظ. التغييرات تطلع في الموقع على طول");
    } catch (err) {
      toast(err.message, true);
      if (err.status === 401) setTimeout(() => location.reload(), 2500);
    } finally { b.disabled = false; b.textContent = "حفظ التغييرات"; }
  };

  addEventListener("beforeunload", (e) => { if (units.length && dirtyCount()) { e.preventDefault(); e.returnValue = ""; } });
  start();
})();
