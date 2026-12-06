(() => {
  "use strict";

  const HIERARCHY = {
    "fondo": 0,
    "sección": 1,
    "serie": 2,
    "subserie": 3,
    "unidad documental simple": 4,
    "unidad documental compuesta": 4,
  };
  const rank = (option) => {
    const value = HIERARCHY[option.textContent.trim().toLowerCase()];
    return undefined === value ? -1 : value;
  };

  const initLevelPicker = (select) => {
    const options = Array.from(select.options);

    select.addEventListener("mousedown", (event) => {
      const option = event.target.closest("option");
      if (!option) {
        return;
      }
      event.preventDefault();

      const selecting = !option.selected;
      const r = rank(option);
      options.forEach((other) => {
        const o = rank(other);
        if (other === option) {
          other.selected = selecting;
        } else if (selecting && r !== -1 && o !== -1 && o < r) {
          other.selected = true;
        } else if (!selecting && r !== -1 && o !== -1 && o > r) {
          other.selected = false;
        }
      });

      select.focus();
      select.dispatchEvent(new Event("change", { bubbles: true }));
    });
  };

  const initSubmitGuard = () => {
    const $ = window.jQuery;
    let busy = false;

    window.addEventListener(
      "submit",
      (event) => {
        const form = event.target;
        if (!form || "clipboard-export-form" !== form.id) {
          return;
        }
        if (busy) {
          event.preventDefault();
          event.stopImmediatePropagation();
          return;
        }
        busy = true;
        const button = form.querySelector("#exportSubmit");
        if (button) {
          button.disabled = true;
        }
        setTimeout(() => {
          if (event.defaultPrevented && !$.active) {
            busy = false;
            if (button) {
              button.disabled = false;
            }
          }
        }, 0);
      },
      true,
    );

    if ($) {
      $(document).ajaxComplete((_event, _xhr, settings) => {
        if (settings && /clipboard\/export(?!Check)/.test(settings.url || "")) {
          busy = false;
          const button = document.getElementById("exportSubmit");
          if (button) {
            button.disabled = false;
          }
        }
      });
    }
  };

  const init = () => {
    if (!document.getElementById("clipboard-export-form")) {
      return;
    }
    document.querySelectorAll("select[data-ah-level-picker]").forEach(initLevelPicker);
    initSubmitGuard();
  };

  if ("loading" === document.readyState) {
    document.addEventListener("DOMContentLoaded", init);
  } else {
    init();
  }
})();
