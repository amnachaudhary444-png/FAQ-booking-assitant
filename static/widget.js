/* Embeddable chat widget.
 * <script src="https://YOUR-ASSISTANT-HOST/static/widget.js" data-api="https://YOUR-ASSISTANT-HOST" defer></script>
 */
(function () {
  const script = document.currentScript;
  const API = (script && script.dataset.api) || "";
  let sessionId = null, phone = "", busy = false;

  const css = `
  .bw-launch{position:fixed;right:20px;bottom:20px;width:56px;height:56px;border-radius:50%;border:0;background:#0f766e;color:#fff;font-size:24px;cursor:pointer;box-shadow:0 4px 14px rgba(0,0,0,.2);z-index:99998}
  .bw-panel{position:fixed;right:20px;bottom:88px;width:360px;max-width:calc(100vw - 32px);height:540px;max-height:calc(100vh - 110px);background:#fff;color:#1f2937;border-radius:14px;box-shadow:0 10px 30px rgba(0,0,0,.25);display:none;flex-direction:column;overflow:hidden;font:14px/1.45 system-ui,sans-serif;z-index:99999}
  .bw-panel.open{display:flex}
  .bw-head{background:#0f766e;color:#fff;padding:12px 14px;font-weight:600;display:flex;justify-content:space-between;align-items:center}
  .bw-head button{background:none;border:0;color:#fff;font-size:18px;cursor:pointer}
  .bw-disc{font-size:11.5px;color:#6b7280;padding:6px 12px;border-bottom:1px solid #e5e7eb;background:#f9fafb}
  .bw-log{flex:1;overflow-y:auto;padding:12px;display:flex;flex-direction:column;gap:8px}
  .bw-msg{max-width:85%;padding:8px 11px;border-radius:12px;white-space:pre-wrap;word-wrap:break-word}
  .bw-bot{background:#f1f5f9;align-self:flex-start}
  .bw-me{background:#0f766e;color:#fff;align-self:flex-end}
  .bw-note{align-self:center;font-size:12px;color:#6b7280}
  .bw-card{border:1px solid #0f766e;border-radius:10px;padding:10px;background:#f0fdfa}
  .bw-card b{display:block;margin-bottom:4px}
  .bw-card .row{display:flex;gap:8px;margin-top:8px}
  .bw-card button{flex:1;padding:7px;border-radius:8px;border:1px solid #0f766e;cursor:pointer;font:inherit}
  .bw-ok{background:#0f766e;color:#fff}.bw-no{background:#fff;color:#0f766e}
  .bw-form{display:flex;border-top:1px solid #e5e7eb}
  .bw-form textarea{flex:1;border:0;padding:10px;resize:none;font:inherit;height:44px;outline:none}
  .bw-form button{border:0;background:#0f766e;color:#fff;padding:0 14px;cursor:pointer}
  .bw-human{font-size:12px;text-align:center;padding:5px;border-top:1px solid #e5e7eb}
  .bw-human a{color:#0f766e;cursor:pointer;text-decoration:underline}`;
  const style = document.createElement("style"); style.textContent = css; document.head.appendChild(style);

  const launch = el("button", "bw-launch", "💬"); launch.setAttribute("aria-label", "Open chat");
  const panel = el("div", "bw-panel"); panel.setAttribute("role", "dialog");
  const head = el("div", "bw-head"); head.append(el("span", "", "Chat with us"));
  const close = el("button", "", "×"); close.setAttribute("aria-label", "Close chat"); head.append(close);
  const disc = el("div", "bw-disc", "");
  const log = el("div", "bw-log"); log.setAttribute("aria-live", "polite");
  const human = el("div", "bw-human"); const humanLink = el("a", "", "Talk to a person"); human.append(humanLink);
  const form = el("form", "bw-form");
  const input = el("textarea"); input.placeholder = "Type your question…"; input.maxLength = 1500;
  const send = el("button", "", "Send"); send.type = "submit"; form.append(input, send);
  panel.append(head, disc, log, human, form);
  document.body.append(launch, panel);

  launch.onclick = async () => { panel.classList.toggle("open"); if (!sessionId) await start(); input.focus(); };
  close.onclick = () => panel.classList.remove("open");
  humanLink.onclick = () => { input.value = "I'd like to talk to a person."; form.requestSubmit(); };
  input.addEventListener("keydown", (e) => { if (e.key === "Enter" && !e.shiftKey) { e.preventDefault(); form.requestSubmit(); } });
  form.onsubmit = async (e) => {
    e.preventDefault();
    const text = input.value.trim(); if (!text || busy) return;
    input.value = ""; add("bw-me", text); await sendMessage(text);
  };

  async function start() {
    const r = await post("/api/session", {});
    sessionId = r.session_id; phone = r.phone; disc.textContent = r.disclaimer; add("bw-bot", r.greeting);
  }

  async function sendMessage(text) {
    busy = true; send.disabled = true;
    const typing = add("bw-note", "typing…");
    try {
      let r;
      try { r = await post("/api/chat", { session_id: sessionId, message: text }); }
      catch (e) { if (e.status === 409) { await start(); r = await post("/api/chat", { session_id: sessionId, message: text }); } else throw e; }
      typing.remove();
      if (r.reply) add("bw-bot", r.reply);
      if (r.pending_booking) card(r.pending_booking);
    } catch (e) {
      typing.remove(); add("bw-bot", "Sorry, I couldn't connect. Please call us" + (phone ? " at " + phone : "") + ".");
    } finally { busy = false; send.disabled = false; }
  }

  function card(h) {
    const c = el("div", "bw-msg bw-bot bw-card");
    c.append(el("b", "", "Please confirm your appointment"));
    [`${h.service} (${h.duration_min} min, ${h.price})`, h.when, `${h.name} · ${h.phone}`].concat(h.email ? [h.email] : [])
      .forEach((t) => c.append(el("div", "", t)));
    const row = el("div", "row"), ok = el("button", "bw-ok", "Confirm"), no = el("button", "bw-no", "Cancel");
    row.append(ok, no); c.append(row); log.append(c); log.scrollTop = log.scrollHeight;
    ok.onclick = async () => {
      ok.disabled = no.disabled = true;
      const r = await post("/api/confirm", { session_id: sessionId, hold_id: h.hold_id }).catch(() => ({ ok: false, message: "Could not reach the server." }));
      row.replaceWith(el("div", "", r.ok ? "✓ Confirmed" : "Not confirmed"));
      add("bw-bot", r.message);
    };
    no.onclick = async () => {
      ok.disabled = no.disabled = true;
      await post("/api/cancel-hold", { session_id: sessionId, hold_id: h.hold_id }).catch(() => {});
      row.replaceWith(el("div", "", "Cancelled, nothing booked"));
    };
  }

  function add(cls, text) { const m = el("div", "bw-msg " + cls, text); log.append(m); log.scrollTop = log.scrollHeight; return m; }
  function el(tag, cls, text) { const e = document.createElement(tag); if (cls) e.className = cls; if (text) e.textContent = text; return e; }
  async function post(path, body) {
    const r = await fetch(API + path, { method: "POST", headers: { "Content-Type": "application/json" }, body: JSON.stringify(body) });
    if (!r.ok) { const err = new Error("HTTP " + r.status); err.status = r.status; throw err; }
    return r.json();
  }
})();
