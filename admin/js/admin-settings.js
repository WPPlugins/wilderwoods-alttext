/**
 * Handles UI interactions for the WilderWoods AltText Settings page.
 * Location: /admin/js/admin-settings.js
 */
document.addEventListener("DOMContentLoaded", function () {
  // Generation Language: Toggle custom text input
  var select = document.getElementById("wp_ai_alt_language_choice");
  var customInput = document.getElementById("wp_ai_alt_custom_language");

  if (select && customInput) {
    select.addEventListener("change", function () {
      if (select.value === "custom") {
        customInput.style.display = "inline-block";
        customInput.focus();
      } else {
        customInput.style.display = "none";
      }
    });
  }
});
