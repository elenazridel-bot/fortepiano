(function () {
  "use strict";

  var ENDPOINT = "api/chat.php";
  var GREETING = "Привет! Я отвечу на вопросы о формате занятий, тарифах и расписании 🎹 Спрашивайте на любом языке.";
  var FALLBACK = "Не получилось ответить. Напишите Елене в Telegram: https://t.me/fortepianozelenaridel";
  var MAX_LEN = 800;
  var HISTORY_LIMIT = 16;

  var state = { open: false, sending: false, history: [] };

  function el(tag, attrs) {
    var node = document.createElement(tag);
    if (attrs) {
      Object.keys(attrs).forEach(function (k) {
        if (k === "class") node.className = attrs[k];
        else if (k === "text") node.textContent = attrs[k];
        else node.setAttribute(k, attrs[k]);
      });
    }
    return node;
  }

  function build() {
    var launcher = el("button", {
      class: "cw-launcher",
      type: "button",
      "aria-label": "Открыть чат с вопросами",
      text: "🎹",
    });

    var panel = el("div", {
      class: "cw-panel",
      role: "dialog",
      "aria-label": "Чат с вопросами о занятиях",
    });

    var header = el("div", { class: "cw-header" });
    var headerText = el("div", {});
    headerText.appendChild(el("strong", { text: "Вопросы про занятия" }));
    headerText.appendChild(el("span", { text: "Отвечает ИИ-помощник по фактам от Елены" }));
    var closeBtn = el("button", {
      class: "cw-close",
      type: "button",
      "aria-label": "Закрыть чат",
      text: "×",
    });
    header.appendChild(headerText);
    header.appendChild(closeBtn);

    var messages = el("div", { class: "cw-messages", "aria-live": "polite" });

    var form = el("form", { class: "cw-form" });
    var input = el("textarea", {
      class: "cw-input",
      rows: "1",
      placeholder: "Спросите про тарифы, расписание...",
      "aria-label": "Ваш вопрос",
    });
    var sendBtn = el("button", { class: "cw-send", type: "submit", text: "Отправить" });
    form.appendChild(input);
    form.appendChild(sendBtn);

    panel.appendChild(header);
    panel.appendChild(messages);
    panel.appendChild(form);

    document.body.appendChild(launcher);
    document.body.appendChild(panel);

    function addMessage(role, text) {
      var cls = role === "user" ? "cw-user" : role === "error" ? "cw-error" : "cw-bot";
      var msg = el("div", { class: "cw-msg " + cls, text: text });
      messages.appendChild(msg);
      messages.scrollTop = messages.scrollHeight;
      return msg;
    }

    function togglePanel(open) {
      state.open = open !== undefined ? open : !state.open;
      panel.classList.toggle("cw-open", state.open);
      if (state.open) {
        if (!messages.children.length) {
          addMessage("bot", GREETING);
        }
        input.focus();
      }
    }

    launcher.addEventListener("click", function () {
      togglePanel();
    });
    closeBtn.addEventListener("click", function () {
      togglePanel(false);
    });
    document.addEventListener("keydown", function (e) {
      if (e.key === "Escape" && state.open) togglePanel(false);
    });

    function submitMessage() {
      var text = input.value.trim();
      if (!text || state.sending) return;
      if (text.length > MAX_LEN) text = text.slice(0, MAX_LEN);

      addMessage("user", text);
      var historyForRequest = state.history.slice();
      state.history.push({ role: "user", content: text });
      input.value = "";
      state.sending = true;
      sendBtn.disabled = true;

      var typing = el("div", { class: "cw-typing", text: "печатает…" });
      messages.appendChild(typing);
      messages.scrollTop = messages.scrollHeight;

      fetch(ENDPOINT, {
        method: "POST",
        headers: { "Content-Type": "application/json" },
        body: JSON.stringify({ message: text, history: historyForRequest }),
      })
        .then(function (res) {
          return res.json().then(function (data) {
            return { ok: res.ok, data: data };
          });
        })
        .then(function (r) {
          typing.remove();
          if (r.ok && r.data && r.data.reply) {
            addMessage("bot", r.data.reply);
            state.history.push({ role: "assistant", content: r.data.reply });
            if (state.history.length > HISTORY_LIMIT) {
              state.history = state.history.slice(-HISTORY_LIMIT);
            }
          } else if (r.data && r.data.reply) {
            addMessage("error", r.data.reply);
          } else {
            addMessage("error", FALLBACK);
          }
        })
        .catch(function () {
          typing.remove();
          addMessage("error", "Проблема с соединением. Попробуйте ещё раз или напишите в Telegram: https://t.me/fortepianozelenaridel");
        })
        .finally(function () {
          state.sending = false;
          sendBtn.disabled = false;
        });
    }

    form.addEventListener("submit", function (e) {
      e.preventDefault();
      submitMessage();
    });

    input.addEventListener("keydown", function (e) {
      if (e.key === "Enter" && !e.shiftKey) {
        e.preventDefault();
        submitMessage();
      }
    });
  }

  if (document.readyState === "loading") {
    document.addEventListener("DOMContentLoaded", build);
  } else {
    build();
  }
})();
