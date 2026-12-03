/**
 * Settings → A/B Testing: experiment editor.
 *
 * - Add / remove experiments and variants (from <template> markup).
 * - Live "Total" for each experiment's variant shares.
 * - With exactly two variants, changing one share sets the other to the
 *   remainder, so the pair always adds up to 100%.
 * - "Split evenly" divides 100% across the variants.
 * - Removing an experiment can be undone until the form is saved
 *   (its inputs are disabled, so they aren't submitted).
 */
(function () {
  "use strict";

  var container = document.querySelector(".phab-experiments");
  if (!container) return;

  var expTemplate = document.getElementById("phab-experiment-template");
  var variantTemplate = document.getElementById("phab-variant-template");

  function round2(n) {
    return Math.round(n * 100) / 100;
  }

  function fromTemplate(template, replacements) {
    var html = template.innerHTML;
    Object.keys(replacements).forEach(function (token) {
      html = html.split(token).join(replacements[token]);
    });
    var wrap = document.createElement("tbody"); // works for <tr> and <div>
    if (/^\s*<tr/i.test(html)) {
      wrap.innerHTML = html.trim();
    } else {
      wrap = document.createElement("div");
      wrap.innerHTML = html.trim();
    }
    return wrap.firstElementChild;
  }

  function weightInputs(exp) {
    return Array.prototype.slice.call(
      exp.querySelectorAll(".phab-variants tbody .phab-variant-weight")
    );
  }

  function updateTotal(exp) {
    var total = weightInputs(exp).reduce(function (sum, input) {
      var v = parseFloat(input.value);
      return sum + (isNaN(v) ? 0 : v);
    }, 0);
    total = round2(total);
    var cell = exp.querySelector(".phab-total");
    if (!cell) return;
    var ok = Math.abs(total - 100) < 0.05;
    cell.textContent = "Total: " + total + "%" + (ok ? "" : " (should be 100%)");
    cell.classList.toggle("phab-total-ok", ok);
    cell.classList.toggle("phab-total-bad", !ok);
  }

  function splitEvenly(exp) {
    var inputs = weightInputs(exp);
    if (!inputs.length) return;
    var each = Math.floor((100 / inputs.length) * 100) / 100;
    inputs.forEach(function (input, i) {
      // Give any rounding remainder to the control (first) variant.
      input.value = i === 0 ? round2(100 - each * (inputs.length - 1)) : each;
    });
    updateTotal(exp);
  }

  function addVariant(exp) {
    var i = exp.getAttribute("data-index");
    var j = parseInt(exp.getAttribute("data-next-variant") || "0", 10);
    exp.setAttribute("data-next-variant", String(j + 1));
    var row = fromTemplate(variantTemplate, { __I__: i, __J__: String(j) });
    exp.querySelector(".phab-variants tbody").appendChild(row);
    splitEvenly(exp);
    var name = row.querySelector(".phab-variant-key");
    if (name) name.focus();
  }

  function addExperiment() {
    var i = parseInt(container.getAttribute("data-next-index") || "0", 10);
    container.setAttribute("data-next-index", String(i + 1));
    var exp = fromTemplate(expTemplate, { __I__: String(i) });
    container.appendChild(exp);
    updateTotal(exp);
    var key = exp.querySelector('input[name$="[key]"]');
    if (key) key.focus();
  }

  function setRemoved(exp, removed) {
    exp.classList.toggle("phab-exp-removed", removed);
    Array.prototype.forEach.call(
      exp.querySelectorAll("input, select, .phab-add-variant, .phab-split-evenly, .phab-remove-variant"),
      function (el) {
        el.disabled = removed;
      }
    );
    var btn = exp.querySelector(".phab-remove-experiment");
    btn.textContent = removed ? "Undo remove" : "Remove";
    var note = exp.querySelector(".phab-removed-note");
    if (removed && !note) {
      note = document.createElement("p");
      note.className = "phab-removed-note";
      note.textContent = "This experiment will be removed when you save. Widgets and pages using its key will show their control.";
      exp.querySelector(".phab-exp-header").after(note);
    } else if (!removed && note) {
      note.remove();
    }
  }

  // Two variants: keep the pair at 100%.
  function balancePair(exp, changed) {
    var inputs = weightInputs(exp);
    if (inputs.length !== 2) return;
    var v = parseFloat(changed.value);
    if (isNaN(v)) return;
    v = Math.min(100, Math.max(0, v));
    var other = inputs[0] === changed ? inputs[1] : inputs[0];
    other.value = round2(100 - v);
  }

  document.addEventListener("click", function (e) {
    var t = e.target;
    if (!(t instanceof Element)) return;

    if (t.closest(".phab-add-experiment")) {
      e.preventDefault();
      addExperiment();
      return;
    }

    var exp = t.closest(".phab-exp");
    if (!exp) return;

    if (t.closest(".phab-add-variant")) {
      e.preventDefault();
      addVariant(exp);
    } else if (t.closest(".phab-split-evenly")) {
      e.preventDefault();
      splitEvenly(exp);
    } else if (t.closest(".phab-remove-variant")) {
      e.preventDefault();
      t.closest("tr").remove();
      updateTotal(exp);
    } else if (t.closest(".phab-remove-experiment")) {
      e.preventDefault();
      if (exp.classList.contains("phab-exp-new") && !exp.classList.contains("phab-exp-removed")) {
        exp.remove(); // never saved: just drop it
      } else {
        setRemoved(exp, !exp.classList.contains("phab-exp-removed"));
      }
    }
  });

  document.addEventListener("input", function (e) {
    var t = e.target;
    if (!(t instanceof Element)) return;
    var exp = t.closest(".phab-exp");
    if (!exp) return;
    if (t.classList.contains("phab-variant-weight")) {
      balancePair(exp, t);
      updateTotal(exp);
    } else if (t.classList.contains("phab-variant-key") || /\[key\]$/.test(t.getAttribute("name") || "")) {
      // Keys are lowercase letters, numbers, _ and -; fix as the user types.
      var cleaned = t.value.toLowerCase().replace(/\s+/g, "_").replace(/[^a-z0-9_\-]/g, "");
      if (cleaned !== t.value) t.value = cleaned;
    }
  });

  Array.prototype.forEach.call(container.querySelectorAll(".phab-exp"), updateTotal);
})();
