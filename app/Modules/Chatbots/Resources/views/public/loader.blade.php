(function () {
  "use strict";
  if (window.WaProChatbotWidgetLoaded) return;
  window.WaProChatbotWidgetLoaded = true;

  const token = {{ Illuminate\Support\Js::from($token) }};
  const configUrl = {{ Illuminate\Support\Js::from($configUrl) }};
  const baseUrl = {{ Illuminate\Support\Js::from($baseUrl) }};
  const embeddedLauncher = document.currentScript?.dataset.externalLauncher === "true";
  const position = document.currentScript?.dataset.position;
  const hostVisitorUid = /^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i.test(document.currentScript?.dataset.visitorUid || "") ? document.currentScript.dataset.visitorUid : null;
  const storageKey = `wapro_widget_${token}`;
  let config = null;
  let session = null;
  try { session = JSON.parse(localStorage.getItem(storageKey) || "null"); } catch {}
  let lastMessageId = 0;
  let polling = null;
  let selectedAttachment = null;

  const style = document.createElement("style");
  style.textContent = `
    .wapro-widget{position:fixed;z-index:2147483647;font-family:Inter,ui-sans-serif,system-ui,-apple-system,BlinkMacSystemFont,"Segoe UI",sans-serif;color:#17211b}
    .wapro-widget.right{right:20px;bottom:20px}.wapro-widget.left{left:20px;bottom:20px}
    .wapro-launcher{border:0;border-radius:999px;padding:13px 18px;background:var(--wapro-primary,#16a34a);color:#fff;font-weight:800;box-shadow:0 18px 45px rgba(15,23,42,.22);cursor:pointer}
    .wapro-panel{display:none;width:min(380px,calc(100vw - 32px));height:min(620px,calc(100vh - 96px));overflow:hidden;border:1px solid #dce5df;border-radius:18px;background:#fff;box-shadow:0 24px 70px rgba(15,23,42,.24)}
    .wapro-panel.open{display:flex;flex-direction:column}.wapro-head{display:flex;align-items:center;justify-content:space-between;gap:12px;background:var(--wapro-primary,#16a34a);color:#fff;padding:16px}
    .wapro-title{font-weight:900}.wapro-close{border:0;background:rgba(255,255,255,.16);color:#fff;border-radius:10px;width:32px;height:32px;cursor:pointer}
    .wapro-messages{flex:1;overflow:auto;background:#f6faf7;padding:14px;display:flex;flex-direction:column;gap:10px}
    .wapro-msg{max-width:85%;border-radius:14px;padding:10px 12px;font-size:14px;line-height:1.5;word-break:break-word;overflow-wrap:anywhere}.wapro-msg.inbound{align-self:flex-end;background:var(--wapro-primary,#16a34a);color:#fff;border-bottom-right-radius:4px}.wapro-msg.outbound{align-self:flex-start;background:#fff;border:1px solid #e3ebe6;border-bottom-left-radius:4px}
    .wapro-msg-body p{margin:0}.wapro-msg-body p+p,.wapro-msg-body p+ul,.wapro-msg-body p+ol,.wapro-msg-body ul+p,.wapro-msg-body ol+p{margin-top:8px}.wapro-msg-body ul,.wapro-msg-body ol{margin:6px 0;padding-left:18px}.wapro-msg-body li+li{margin-top:3px}.wapro-msg-body strong{font-weight:700}
    .wapro-form{display:grid;gap:8px;border-top:1px solid #e4ece7;background:#fff;padding:12px}.wapro-fields{display:grid;gap:8px}.wapro-input,.wapro-text{width:100%;box-sizing:border-box;border:1px solid #d8e2dc;border-radius:12px;padding:10px 12px;font:inherit;font-size:14px;outline:none}
    .wapro-send,.wapro-attach{border:0;border-radius:12px;background:var(--wapro-primary,#16a34a);color:#fff;font-weight:800;padding:10px 14px;cursor:pointer}.wapro-attach{width:42px;padding:0;background:#eef6f1;color:var(--wapro-primary,#16a34a)}
    .wapro-row{display:flex;gap:8px}.wapro-row .wapro-text{flex:1}.wapro-note{font-size:12px;color:#647067}.wapro-file-input{display:none}.wapro-file-pill{display:none;align-items:center;justify-content:space-between;gap:8px;border:1px solid #d8e2dc;border-radius:12px;background:#f6faf7;padding:8px 10px;font-size:12px;color:#17211b}.wapro-file-pill.visible{display:flex}.wapro-file-clear{border:0;background:transparent;color:#647067;cursor:pointer;font-size:16px}
    .wapro-attachment{display:block;margin-bottom:7px;overflow:hidden;border-radius:12px;color:inherit;text-decoration:none}.wapro-attachment img{display:block;max-width:100%;max-height:220px;object-fit:cover}.wapro-file-card{display:flex;align-items:center;gap:10px;border:1px solid #e3ebe6;background:rgba(255,255,255,.35);padding:10px}.wapro-file-icon{display:grid;place-items:center;width:34px;height:34px;border-radius:9px;background:rgba(22,163,74,.12);font-weight:900}.wapro-file-name{display:block;max-width:210px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;font-weight:800}.wapro-file-size{display:block;font-size:11px;opacity:.72}
    .wapro-product-link{color:inherit;font-weight:600;text-decoration:underline;text-underline-offset:2px;transition:opacity 0.15s}.wapro-product-link:hover{opacity:.8}.wapro-msg.outbound .wapro-product-link{color:var(--wapro-primary,#16a34a)}
    .wapro-products{display:grid;gap:8px;margin-top:8px}.wapro-product-card{border:1px solid #e3ebe6;border-radius:12px;background:#fff;color:#14231b;overflow:hidden}.wapro-product-title{display:block;padding:8px 10px 4px;font-weight:800;font-size:13px;color:inherit;text-decoration:none}.wapro-product-colors{display:flex;gap:6px;overflow-x:auto;padding:4px 10px 8px}.wapro-product-color{flex:0 0 auto;width:92px;color:inherit;text-decoration:none;font-size:11px}.wapro-product-color img{display:block;width:92px;height:92px;object-fit:cover;border-radius:8px;background:#f2f5f3}.wapro-product-color-label{display:flex;align-items:center;gap:4px;margin-top:4px;font-weight:700}.wapro-product-color-label span{overflow:hidden;text-overflow:ellipsis;white-space:nowrap}.wapro-color-dot{flex:0 0 auto;width:10px;height:10px;border-radius:999px;border:1px solid rgba(20,35,27,.22)}.wapro-color-swatches{display:flex;flex-wrap:wrap;gap:5px;padding:0 10px 8px}.wapro-color-pill{display:inline-flex;align-items:center;gap:5px;padding:3px 8px;border:1px solid #dce5df;border-radius:999px;background:#f7faf8;color:#17211b;font-size:11px;font-weight:600;text-decoration:none}.wapro-color-pill:hover{border-color:var(--wapro-primary,#16a34a)}.wapro-product-price{padding:0 10px 6px;font-size:12px;opacity:.8}.wapro-product-cta{display:block;margin:0 10px 10px;padding:7px 10px;border-radius:8px;background:var(--wapro-primary,#16a34a);color:#fff;text-align:center;font-weight:800;font-size:12px;text-decoration:none}
    .wapro-msg.pending{opacity:.75}
    .wapro-typing{align-self:flex-start;display:flex;gap:4px;align-items:center;background:#fff;border:1px solid #e3ebe6;border-radius:14px;border-bottom-left-radius:4px;padding:12px 14px}
    .wapro-typing span{width:7px;height:7px;border-radius:50%;background:#9aa8a0;animation:wapro-bounce 1.2s infinite ease-in-out}
    .wapro-typing span:nth-child(2){animation-delay:.15s}.wapro-typing span:nth-child(3){animation-delay:.3s}
    @keyframes wapro-bounce{0%,60%,100%{transform:translateY(0);opacity:.5}30%{transform:translateY(-4px);opacity:1}}
    @media (prefers-reduced-motion:reduce){.wapro-typing span{animation:none}}
  `;
  document.head.appendChild(style);

  const root = document.createElement("div");
  root.className = "wapro-widget right";
  root.innerHTML = `
    <button class="wapro-launcher" type="button">Chat</button>
    <section class="wapro-panel" aria-live="polite">
      <header class="wapro-head"><div><div class="wapro-title">Chat</div><small>Usually replies instantly</small></div><button class="wapro-close" type="button">×</button></header>
      <main class="wapro-messages"></main>
      <form class="wapro-form">
        <div class="wapro-fields"></div>
        <div class="wapro-file-pill"><span></span><button class="wapro-file-clear" type="button" aria-label="Remove attachment">×</button></div>
        <div class="wapro-row"><button class="wapro-attach" type="button" aria-label="Attach file">+</button><input class="wapro-file-input" name="attachment" type="file" accept="image/*,video/mp4,video/quicktime,audio/*,.pdf,.txt,.doc,.docx,.xls,.xlsx"><input class="wapro-text" name="message" placeholder="Type your message..." autocomplete="off"><button class="wapro-send" type="submit">Send</button></div>
        <div class="wapro-note"></div>
      </form>
    </section>
  `;
  document.body.appendChild(root);

  const launcher = root.querySelector(".wapro-launcher");
  if (embeddedLauncher) launcher.hidden = true;
  const panel = root.querySelector(".wapro-panel");
  const close = root.querySelector(".wapro-close");
  const messages = root.querySelector(".wapro-messages");
  const form = root.querySelector(".wapro-form");
  const fields = root.querySelector(".wapro-fields");
  const note = root.querySelector(".wapro-note");
  const attachmentInput = root.querySelector(".wapro-file-input");
  const attachButton = root.querySelector(".wapro-attach");
  const filePill = root.querySelector(".wapro-file-pill");
  const filePillText = root.querySelector(".wapro-file-pill span");
  const fileClear = root.querySelector(".wapro-file-clear");

  function postJson(url, payload) {
    return fetch(url, {
      method: "POST",
      headers: {"Accept":"application/json","Content-Type":"application/json"},
      body: JSON.stringify(payload || {})
    }).then(async (response) => {
      const data = await response.json().catch(() => ({}));
      if (!response.ok) throw new Error(data.message || "Request failed.");
      return data;
    });
  }

  function scrollToEnd() {
    messages.scrollTop = messages.scrollHeight;
  }

  function showTyping() {
    if (messages.querySelector(".wapro-typing")) return;
    const typing = document.createElement("div");
    typing.className = "wapro-typing";
    typing.setAttribute("role", "status");
    typing.setAttribute("aria-label", "Typing");
    typing.innerHTML = "<span></span><span></span><span></span>";
    messages.appendChild(typing);
    scrollToEnd();
  }

  function hideTyping() {
    messages.querySelector(".wapro-typing")?.remove();
  }

  function formatInlineMarkdown(value) {
    return value
      .replace(/\*\*\[([^\]]+)\]\((https?:\/\/[^\s)"']+)\)\*\*/g, '<a href="$2" target="_blank" rel="noopener" class="wapro-product-link">$1</a>')
      .replace(/\[([^\]]+)\]\((https?:\/\/[^\s)"']+)\)/g, '<a href="$2" target="_blank" rel="noopener" class="wapro-product-link">$1</a>')
      .replace(/\*\*([^*\n]+)\*\*/g, "<strong>$1</strong>")
      .replace(/(^|[^*])\*([^*\n]+)\*(?!\*)/g, "$1<em>$2</em>");
  }

  function formatMessageBody(raw) {
    const escaped = String(raw || "")
      .replace(/&/g, "&amp;")
      .replace(/</g, "&lt;")
      .replace(/>/g, "&gt;")
      .replace(/"/g, "&quot;");
    const lines = escaped.replace(/\r\n?/g, "\n").split("\n");
    const blocks = [];
    let listType = null;
    let listItems = [];
    let paragraph = [];

    const flushParagraph = () => {
      if (!paragraph.length) return;
      blocks.push(`<p>${paragraph.map(formatInlineMarkdown).join("<br>")}</p>`);
      paragraph = [];
    };
    const flushList = () => {
      if (!listType || !listItems.length) return;
      blocks.push(`<${listType}>${listItems.map((item) => `<li>${formatInlineMarkdown(item)}</li>`).join("")}</${listType}>`);
      listType = null;
      listItems = [];
    };

    lines.forEach((line) => {
      const trimmed = line.trim();
      const ordered = trimmed.match(/^\d+\.\s+(.*)$/);
      const unordered = trimmed.match(/^[-*•]\s+(.*)$/);
      if (ordered) {
        flushParagraph();
        if (listType && listType !== "ol") flushList();
        listType = "ol";
        listItems.push(ordered[1]);
      } else if (unordered) {
        flushParagraph();
        if (listType && listType !== "ul") flushList();
        listType = "ul";
        listItems.push(unordered[1]);
      } else if (!trimmed) {
        flushParagraph();
        flushList();
      } else {
        flushList();
        paragraph.push(trimmed);
      }
    });

    flushParagraph();
    flushList();
    return blocks.join("");
  }

  function appendMessage(message) {
    if (!message || document.querySelector(`[data-wapro-id="${message.id}"]`)) return;
    if (message.direction === "outbound") hideTyping();
    const bubble = document.createElement("div");
    bubble.className = `wapro-msg ${message.direction}`;
    bubble.dataset.waproId = message.id;
    if (message.attachment) bubble.appendChild(renderAttachment(message.attachment));
    if (message.body && (!message.attachment || message.body !== message.attachment.name)) {
      const text = document.createElement("div");
      text.className = "wapro-msg-body";
      text.innerHTML = formatMessageBody(message.body);
      bubble.appendChild(text);
    }
    if (Array.isArray(message.products) && message.products.length) bubble.appendChild(renderProducts(message.products));
    const typing = messages.querySelector(".wapro-typing");
    if (typing) messages.insertBefore(bubble, typing); else messages.appendChild(bubble);
    if (!Number.isNaN(Number(message.id))) lastMessageId = Math.max(lastMessageId, Number(message.id));
    scrollToEnd();
    return bubble;
  }

  function safeUrl(value) {
    try {
      const url = new URL(String(value || ""), location.href);
      return ["http:", "https:"].includes(url.protocol) ? url.href : null;
    } catch { return null; }
  }

  function safeHex(value) {
    const trimmed = String(value || "").trim();
    return /^#[0-9a-fA-F]{3,8}$/.test(trimmed) ? trimmed : null;
  }

  function renderProducts(products) {
    const list = document.createElement("div");
    list.className = "wapro-products";
    products.slice(0, 3).forEach((product) => {
      const href = safeUrl(product.url);
      const card = document.createElement("div");
      card.className = "wapro-product-card";
      const title = document.createElement(href ? "a" : "span");
      title.className = "wapro-product-title";
      title.textContent = product.name || "";
      if (href) { title.href = href; title.target = "_blank"; title.rel = "noopener"; }
      card.appendChild(title);
      const allColors = Array.isArray(product.swatches) && product.swatches.length ? product.swatches : (product.colors || []);
      const colors = document.createElement("div");
      colors.className = "wapro-product-colors";
      allColors.forEach((color) => {
        const image = safeUrl(color.image_url);
        if (!image) return;
        const tile = document.createElement(href ? "a" : "span");
        tile.className = "wapro-product-color";
        if (href) { tile.href = href; tile.target = "_blank"; tile.rel = "noopener"; }
        const img = document.createElement("img");
        img.src = image;
        img.alt = `${product.name || ""} ${color.color || ""}`.trim();
        img.loading = "lazy";
        const label = document.createElement("div");
        label.className = "wapro-product-color-label";
        const hex = safeHex(color.hex_code);
        if (hex) {
          const dot = document.createElement("i");
          dot.className = "wapro-color-dot";
          dot.style.background = hex;
          label.appendChild(dot);
        }
        const name = document.createElement("span");
        name.textContent = color.color || "";
        label.appendChild(name);
        tile.appendChild(img);
        tile.appendChild(label);
        colors.appendChild(tile);
      });
      if (colors.childElementCount) card.appendChild(colors);
      const namedColors = allColors.filter((color) => color && color.color);
      if (namedColors.length) {
        const swatches = document.createElement("div");
        swatches.className = "wapro-color-swatches";
        namedColors.forEach((color) => {
          const pill = document.createElement(href ? "a" : "span");
          pill.className = "wapro-color-pill";
          if (href) { pill.href = href; pill.target = "_blank"; pill.rel = "noopener"; }
          const hex = safeHex(color.hex_code);
          if (hex) {
            const dot = document.createElement("i");
            dot.className = "wapro-color-dot";
            dot.style.background = hex;
            pill.appendChild(dot);
          }
          const label = document.createElement("span");
          label.textContent = color.color;
          pill.appendChild(label);
          swatches.appendChild(pill);
        });
        card.appendChild(swatches);
      }
      const priceLine = (product.colors || []).find((color) => color.price_line)?.price_line;
      if (priceLine) {
        const price = document.createElement("div");
        price.className = "wapro-product-price";
        const extra = Array.isArray(product.swatches) && product.swatches.length ? 0 : product.more_colors;
        price.textContent = priceLine + (extra ? ` · +${extra} more colors` : "");
        card.appendChild(price);
      }
      if (href) {
        const cta = document.createElement("a");
        cta.className = "wapro-product-cta";
        cta.href = href; cta.target = "_blank"; cta.rel = "noopener";
        cta.textContent = "View & order";
        card.appendChild(cta);
      }
      list.appendChild(card);
    });
    return list;
  }

  function renderAttachment(attachment) {
    const link = document.createElement("a");
    link.className = "wapro-attachment";
    link.href = attachment.url;
    link.target = "_blank";
    link.rel = "noopener";

    if (attachment.type === "image") {
      const image = document.createElement("img");
      image.src = attachment.url;
      image.alt = attachment.name || "";
      link.appendChild(image);
      return link;
    }

    const card = document.createElement("span");
    card.className = "wapro-file-card";
    const icon = document.createElement("span");
    icon.className = "wapro-file-icon";
    icon.textContent = "FILE";
    const meta = document.createElement("span");
    const name = document.createElement("span");
    name.className = "wapro-file-name";
    name.textContent = attachment.name || "Attachment";
    const size = document.createElement("span");
    size.className = "wapro-file-size";
    size.textContent = formatFileSize(attachment.size);
    meta.appendChild(name);
    meta.appendChild(size);
    card.appendChild(icon);
    card.appendChild(meta);
    link.appendChild(card);
    return link;
  }

  function formatFileSize(size) {
    if (!size) return "";
    if (size < 1024 * 1024) return `${Math.ceil(size / 1024)} KB`;
    return `${(size / 1024 / 1024).toFixed(1)} MB`;
  }

  function renderFields() {
    fields.innerHTML = "";
    if (session) return;
    (config.lead_fields || []).forEach((field) => {
      const input = document.createElement("input");
      input.className = "wapro-input";
      input.name = field;
      input.placeholder = field.charAt(0).toUpperCase() + field.slice(1) + " (optional)";
      input.type = field === "email" ? "email" : "text";
      fields.appendChild(input);
    });
  }

  async function ensureSession() {
    if (session?.session_token) return session;
    const payload = {visitor_uid: hostVisitorUid || (crypto.randomUUID ? crypto.randomUUID() : String(Date.now())), page_url: location.href, timezone: Intl.DateTimeFormat().resolvedOptions().timeZone};
    fields.querySelectorAll("input").forEach((input) => payload[input.name] = input.value);
    session = await postJson(`${baseUrl}/widgets/chatbot/${token}/sessions`, payload);
    try { localStorage.setItem(storageKey, JSON.stringify(session)); } catch {}
    renderFields();
    return session;
  }

  async function poll() {
    if (!session?.session_token) return;
    const response = await fetch(`${baseUrl}/widgets/chatbot/${token}/sessions/${session.session_token}/messages?after_id=${lastMessageId}`, {headers: {"Accept":"application/json"}});
    if (!response.ok) return;
    const data = await response.json();
    (data.messages || []).forEach(appendMessage);
  }

  function setAttachment(file) {
    selectedAttachment = file || null;
    filePill.classList.toggle("visible", Boolean(selectedAttachment));
    filePillText.textContent = selectedAttachment ? `${selectedAttachment.name} - ${formatFileSize(selectedAttachment.size)}` : "";
  }

  async function boot() {
    config = await fetch(configUrl, {headers: {"Accept":"application/json"}}).then((response) => {
      if (!response.ok) throw new Error("Chat unavailable");
      return response.json();
    });
    root.className = `wapro-widget ${position || config.settings.position || "right"}`;
    root.style.setProperty("--wapro-primary", config.settings.primary_color || "#16a34a");
    launcher.textContent = config.settings.launcher_label || "Chat";
    root.querySelector(".wapro-title").textContent = config.name || "Chat";
    renderFields();
    if (config.greeting) appendMessage({id: "greeting", direction: "outbound", body: config.greeting});
  }

  function openPanel() {
    panel.classList.add("open");
    launcher.style.display = "none";
    polling = polling || setInterval(() => poll().catch(() => {}), 4000);
    poll().catch(() => {});
    panel.querySelector(".wapro-close").focus();
  }
  launcher.addEventListener("click", openPanel);

  close.addEventListener("click", () => {
    panel.classList.remove("open");
    launcher.style.display = "";
    clearInterval(polling);
    polling = null;
    window.dispatchEvent(new CustomEvent("wapro-chatbot-closed"));
  });

  attachButton.addEventListener("click", () => attachmentInput.click());
  attachmentInput.addEventListener("change", () => setAttachment(attachmentInput.files?.[0] || null));
  fileClear.addEventListener("click", () => {
    attachmentInput.value = "";
    setAttachment(null);
  });

  form.addEventListener("submit", async (event) => {
    event.preventDefault();
    const input = form.elements.message;
    const text = input.value.trim();
    if (!text && !selectedAttachment) return;
    note.textContent = "";
    input.value = "";
    const pendingId = `pending-${Date.now()}`;
    const pendingFile = selectedAttachment;
    const pending = appendMessage({
      id: pendingId,
      direction: "inbound",
      body: text,
      attachment: pendingFile ? {type: "file", url: "#", name: pendingFile.name, size: pendingFile.size} : null
    });
    pending?.classList.add("pending");
    pending?.querySelector("a")?.removeAttribute("href");
    showTyping();
    try {
      await ensureSession();
      const payload = new FormData();
      payload.append("session_token", session.session_token);
      payload.append("message", text);
      payload.append("page_url", location.href);
      if (selectedAttachment) payload.append("attachment", selectedAttachment);
      const data = await fetch(`${baseUrl}/widgets/chatbot/${token}/messages`, {
        method: "POST",
        headers: {"Accept":"application/json"},
        body: payload
      }).then(async (response) => {
        const data = await response.json().catch(() => ({}));
        if (!response.ok) throw new Error(data.message || "Request failed.");
        return data;
      });
      attachmentInput.value = "";
      setAttachment(null);
      pending?.remove();
      appendMessage(data.message);
      appendMessage(data.reply);
      hideTyping();
      note.textContent = data.error || "";
    } catch (error) {
      hideTyping();
      pending?.classList.remove("pending");
      note.textContent = "Message not sent. Please try again.";
    }
  });

  const ready = boot();
  window.WaProChatbotWidget = {
    token,
    ready,
    open: openPanel,
    destroy() {
      clearInterval(polling);
      root.remove();
      style.remove();
      delete window.WaProChatbotWidget;
      window.WaProChatbotWidgetLoaded = false;
    }
  };
  ready.catch(() => {
    launcher.textContent = "Chat unavailable";
    launcher.disabled = true;
  });
})();
