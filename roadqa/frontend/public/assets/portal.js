"use strict";

document.querySelectorAll(".copy-uuid").forEach((button) => {
  button.addEventListener("click", () => {
    const uuid = button.dataset.uuid;
    const input = document.querySelector('.segments-validate input[name="sample_uuid"]');
    if (!uuid || !input) return;
    input.value = uuid;
    input.focus();
    input.scrollIntoView({ behavior: "smooth", block: "center" });
  });
});
