/**
 * Advanced Bulk Dashboard Operations & Progress Handling
 * Location: /admin/js/bulk-process.js
 *
 * PART 1: Core Polling Engine & UI State Tracker
 */
jQuery(document).ready(function ($) {
  let pollTimer = null;
  let isPolling = false;
  let activeXhr = null; // Guard against overlapping AJAX calls

  // Tracks the current credit balance across EVERY page this script runs on
  // (Bulk Dashboard, Media Library List View, Grid View). Seeded from the
  // localized value (present on all pages), then kept fresh by poll
  // responses and by single/grid generation responses. Deliberately NOT
  // read from a specific DOM element here, since #wp-ai-alt-credits-value
  // only exists on the Bulk Dashboard page — reading it directly on other
  // screens would silently see "not found" and treat credits as 0.
  let knownCreditsRemaining =
    typeof wpAiAltGenData !== "undefined" &&
    typeof wpAiAltGenData.credit_balance !== "undefined"
      ? parseInt(wpAiAltGenData.credit_balance, 10)
      : 0;

  // Distinguishes "we've confirmed this account's real balance (possibly 0)"
  // from "this is just the default 0 because the account has never been
  // registered with WilderWoods AltText Cloud yet." A fresh install shows 0 credits
  // locally until the first Generate click or Settings visit registers it —
  // without this flag, the "disable buttons at 0 credits" guard below would
  // permanently block that very first click, since it can't tell the two
  // cases apart. Becomes true the moment any real server response arrives.
  let creditsKnown =
    typeof wpAiAltGenData !== "undefined" &&
    !!wpAiAltGenData.account_initialized;

  function updateKnownCredits(value) {
    if (value === null || value === undefined) return;
    knownCreditsRemaining = parseInt(value, 10) || 0;
    creditsKnown = true;

    // Reflect into any credit-display elements present on THIS page.
    const $bulkValue = $("#wp-ai-alt-credits-value");
    if ($bulkValue.length)
      $bulkValue.text(knownCreditsRemaining.toLocaleString());

    $(".wp-ai-alt-list-credits-value").text(
      knownCreditsRemaining.toLocaleString(),
    );
    $(".wp-ai-grid-credits-number").text(
      knownCreditsRemaining.toLocaleString(),
    );
  }

  // Sync renderedLogCount with existing server-rendered DOM elements on page load
  let renderedLogCount = $("#wp-ai-alt-gen-log p").length;

  // ------------------------------------------------------------------
  // 0. TARGET GUARD & BULK QUEUE STATE LOCKOUT
  // ------------------------------------------------------------------
  function hasActiveTargets() {
    if (
      typeof wpAiAltGenData !== "undefined" &&
      typeof wpAiAltGenData.has_active_targets !== "undefined"
    ) {
      return Boolean(wpAiAltGenData.has_active_targets);
    }
    if ($(".wp-ai-alt-gen-setting-target").length) {
      return $(".wp-ai-alt-gen-setting-target:checked").length > 0;
    }
    return true;
  }

  /**
   * Dynamically applies enable/disable states and helper label text
   * across List and Grid views based on target settings and running queue state.
   */
  function applyTargetGuard(isQueueRunning = false) {
    const active = hasActiveTargets();
    const currentCredits = knownCreditsRemaining;
    const outOfCredits = creditsKnown && currentCredits <= 0;

    // Determine the correct tooltip based on state
    let disabledTooltip = "";
    if (!active) {
      disabledTooltip =
        "Select at least one metadata target in settings to generate.";
    } else if (outOfCredits) {
      disabledTooltip =
        "No credits remaining. Please purchase more credits in Settings.";
    } else if (isQueueRunning) {
      disabledTooltip = "Bulk background queue is currently running.";
    }

    const targetFieldsText =
      typeof wpAiAltGenData !== "undefined" && wpAiAltGenData.formatted_targets
        ? wpAiAltGenData.formatted_targets
        : "alt text";

    const labelText = isQueueRunning
      ? "- bulk queue is currently running"
      : `- Target fields: ${targetFieldsText}`;

    // Universal single-generator selector covering List View table rows, Quick Edit, and Grid Modal sidebars
    const $singleButtons = $(
      ".wp-ai-single-generate-btn, .wp-ai-grid-generate-btn",
    );

    // 1. Update status labels across both view types
    $(".wp-ai-target-fields-label").find("em").text(labelText);

    // 2. Synchronize single generator buttons
    $singleButtons.each(function () {
      const $btn = $(this);

      if (!active || isQueueRunning || outOfCredits) {
        $btn
          .prop("disabled", true)
          .attr("title", disabledTooltip)
          .css("opacity", "0.5");
      } else if (!$btn.hasClass("wp-ai-table-locked")) {
        $btn.prop("disabled", false).removeAttr("title").css("opacity", "1");
      }
    });

    // 3. Bulk action start button
    const $startBtn = $("#wp-ai-alt-gen-start");
    if ($startBtn.length) {
      if (!active || isQueueRunning || outOfCredits) {
        $startBtn.prop("disabled", true).attr("title", disabledTooltip);
      } else {
        $startBtn.prop("disabled", false).removeAttr("title");
      }
    }
  }

  // Initial target check on page load
  applyTargetGuard(false);

  // Listen for WP Media Grid Modal opening without using deprecated DOMNodeInserted
  $(document).on("click", ".attachment, .media-modal-content", function () {
    checkQueueStatus();
  });

  // Settings Page Live Target Checkbox Listener
  $(document).on("change", ".wp-ai-alt-gen-setting-target", function () {
    applyTargetGuard(false);
  });

  // 1. UTILITY: Automatically scroll the activity log to the bottom safely
  function scrollLog() {
    const logBox = document.getElementById("wp-ai-alt-gen-log");
    if (logBox) {
      logBox.scrollTop = logBox.scrollHeight;
    }
  }

  // 2. UTILITY: Render Copy Log Button directly below the log container if not present
  function renderCopyButton() {
    if (
      $("#wp-ai-alt-gen-log").text().trim().length > 0 &&
      $("#wp-ai-alt-gen-copy-log-btn").length === 0
    ) {
      const $copyBtn = $(`
        <button id="wp-ai-alt-gen-copy-log-btn" class="button button-secondary" style="margin-top:8px; display:inline-flex; align-items:center; gap:4px;">
          📋 Copy Log
        </button>
      `);
      $("#wp-ai-alt-gen-log-box").append($copyBtn);
    }
  }

  renderCopyButton();

  // 3. UTILITY: Efficiently append only NEW log entries to the DOM
  function updateLogDisplay(logEntries, isFinal = false) {
    if (!logEntries || !logEntries.length) return;

    const $logContainer = $("#wp-ai-alt-gen-log");

    if (logEntries.length < renderedLogCount) {
      $logContainer.empty();
      renderedLogCount = 0;
    }

    if (logEntries.length > renderedLogCount) {
      if (renderedLogCount === 0) {
        $logContainer.empty();
      }

      const newEntries = logEntries.slice(renderedLogCount);
      const fragment = document.createDocumentFragment();

      newEntries.forEach(function (line) {
        const p = document.createElement("p");
        p.style.cssText = isFinal
          ? "color:#50575e; margin:4px 0; font-family:monospace;"
          : "color:#50575e; margin:4px 0; border-bottom:1px solid #f0f0f1; padding-bottom:2px; font-family:monospace;";
        p.textContent = line;
        fragment.appendChild(p);
      });

      $logContainer.append(fragment);
      renderedLogCount = logEntries.length;

      scrollLog();
    }

    renderCopyButton();
  }

  // 4. FREEMIUS: Sends the user to the settings page to buy more credits.
  // (Checkout now happens via direct hosted-checkout links built server-side
  // in class-admin-settings.php, not a JS SDK modal, so this just navigates
  // there rather than trying to open a checkout popup itself.)
  window.altcraftTriggerCreditPurchase = function () {
    window.location.href = "options-general.php?page=altcraft-ai-alt-generator";
  };

  // 5. CORE: Safe recursive scheduler for state polling
  function scheduleNextPoll(delay = 3000) {
    clearTimeout(pollTimer);
    pollTimer = setTimeout(checkQueueStatus, delay);
  }

  function stopPolling() {
    isPolling = false;
    clearTimeout(pollTimer);
    pollTimer = null;
    if (activeXhr) {
      activeXhr.abort();
      activeXhr = null;
    }
  }

  // 6. CORE: Poll real-time status across Bulk Dashboard and Media Library screens
  function checkQueueStatus() {
    // If a check is already in-flight, skip scheduling a duplicate pass
    if (activeXhr) return;

    activeXhr = $.post(wpAiAltGenData.ajax_url, {
      action: "wp_ai_alt_gen_get_realtime_status",
      nonce: wpAiAltGenData.nonce,
    })
      .done(function (response) {
        if (response.success && response.data) {
          const status = response.data;
          const isQueueActive = Boolean(status.active);

          // Update the live credit counter globally
          if (typeof status.credits_remaining !== "undefined") {
            updateKnownCredits(status.credits_remaining);
          }

          // Real-time lock/unlock across all Media views (List + Grid)
          applyTargetGuard(isQueueActive);

          // Dashboard-specific UI updates (if on Bulk Page DOM)
          if ($("#wp-ai-alt-gen-fresh-ui").length) {
            if (isQueueActive) {
              $("#wp-ai-alt-gen-fresh-ui").hide();
              $("#wp-ai-alt-gen-summary-view").hide();
              $("#wp-ai-alt-gen-progress-area").show();
              $("#wp-ai-alt-gen-active-ui").show();
              $("#wp-ai-alt-gen-log-box").show();

              $("#wp-ai-alt-gen-bar").css("width", status.percent + "%");
              $("#wp-ai-alt-gen-status-text").html(
                `Optimizing images: <strong>${status.processed}</strong> of <strong>${status.total}</strong> complete (${status.percent}%)...`,
              );

              updateLogDisplay(status.log, false);
            } else {
              if ($("#wp-ai-alt-gen-progress-area").is(":visible")) {
                if (status.total > 0) {
                  $("#wp-ai-alt-gen-bar").css("width", "100%");
                  $("#wp-ai-alt-gen-progress-area").hide();

                  let completionHtml = `<h3>🎉 ${wpAiAltGenData.labels.complete}</h3>`;
                  completionHtml += `<p style="font-size:14px; margin:5px 0;">✅ Successful: <strong>${status.processed_success}</strong></p>`;
                  completionHtml += `<p style="font-size:14px; margin:5px 0;">❌ Failed: <strong>${status.processed_failed}</strong></p>`;

                  if (status.has_fails && !status.halted_no_credits) {
                    completionHtml += `
                      <div style="margin-top:15px; display:flex; gap:10px; align-items:center;">
                        <button id="wp-ai-alt-gen-retry-btn" class="button button-secondary">
                          🔄 Retry Failed Images
                        </button>
                        <button id="wp-ai-alt-gen-clear-summary" class="button button-link" style="color:#646970;">
                          Clear Summary
                        </button>
                      </div>`;
                  } else {
                    completionHtml += `
                      <button id="wp-ai-alt-gen-clear-summary" class="button button-primary" style="margin-top:15px;">
                        Done
                      </button>`;
                  }

                  $("#wp-ai-alt-gen-summary-view")
                    .html(completionHtml)
                    .slideDown(200);

                  updateLogDisplay(status.log, true);
                }
              }
            }
          }
        }
      })
      .always(function () {
        activeXhr = null;
        scheduleNextPoll(3000);
      });
  }

  // 7. ACTION: Copy Activity Log to Clipboard
  $(document).on("click", "#wp-ai-alt-gen-copy-log-btn", function (e) {
    e.preventDefault();
    const $btn = $(this);
    const logText = $("#wp-ai-alt-gen-log")
      .text()
      .split("\n")
      .map((line) => line.trim())
      .filter((line) => line.length > 0)
      .join("\n");

    if (!logText) return;

    navigator.clipboard
      .writeText(logText)
      .then(function () {
        const originalText = $btn.text();
        $btn.text("✓ Copied!");
        setTimeout(() => $btn.text(originalText), 2000);
      })
      .catch(function () {
        alert("Failed to copy log contents to clipboard.");
      });
  });

  // 8. ACTION: Click event handler to spin up initial background jobs
  $(document).on("click", "#wp-ai-alt-gen-start", function (e) {
    e.preventDefault();
    const $btn = $(this);

    if (!hasActiveTargets()) {
      alert(
        "Please enable at least one metadata target (Alt Text, Title, Caption, or Description) in settings before starting.",
      );
      return;
    }

    $btn.prop("disabled", true).text(wpAiAltGenData.labels.initializing);

    $.post(
      wpAiAltGenData.ajax_url,
      {
        action: "wp_ai_alt_gen_start_background_job",
        nonce: wpAiAltGenData.nonce,
      },
      function (response) {
        if (response.success) {
          $("#wp-ai-alt-gen-fresh-ui").hide();
          $("#wp-ai-alt-gen-summary-view").hide();
          $("#wp-ai-alt-gen-progress-area").show();
          $("#wp-ai-alt-gen-active-ui").show();
          $("#wp-ai-alt-gen-log-box").show();

          renderedLogCount = 0;
          $("#wp-ai-alt-gen-log").empty();
          checkQueueStatus();
        } else {
          alert(response.data.message || "Initialization Failure");
          $btn
            .prop("disabled", false)
            .text("Run Bulk Generation in Background");
        }
      },
    );
  });

  // 9. ACTION: Retry Processing Loop Handler
  $(document).on("click", "#wp-ai-alt-gen-retry-btn", function (e) {
    e.preventDefault();
    const $btn = $(this);
    $btn.prop("disabled", true).text("Re-queueing failed items...");

    $.post(
      wpAiAltGenData.ajax_url,
      {
        action: "wp_ai_alt_gen_retry_failed_images",
        nonce: wpAiAltGenData.nonce,
      },
      function (response) {
        if (response.success) {
          $("#wp-ai-alt-gen-summary-view").hide();
          $("#wp-ai-alt-gen-bar").css("width", "0%");
          $("#wp-ai-alt-gen-status-text").text(
            "Re-initializing retry operation batch lanes...",
          );
          $("#wp-ai-alt-gen-progress-area").show();

          checkQueueStatus();
        } else {
          alert(response.data.message || "Retry Hook Initialization Failure");
          $btn.prop("disabled", false).text("🔄 Retry Failed Images");
        }
      },
    );
  });

  // 10. ACTION: Forceful queue cancellation with retained log & live count update
  $(document).on("click", "#wp-ai-alt-gen-cancel", function (e) {
    e.preventDefault();
    if (
      !confirm(
        "Are you certain you want to forcefully terminate the current background operation queue lines?",
      )
    ) {
      return;
    }

    const $cancelBtn = $(this);
    $cancelBtn.prop("disabled", true).text("Cancelling...");

    $.post(
      wpAiAltGenData.ajax_url,
      {
        action: "wp_ai_alt_gen_cancel_bulk_queue",
        nonce: wpAiAltGenData.nonce,
      },
      function (response) {
        $cancelBtn.prop("disabled", false).text("Cancel Queue");
        $("#wp-ai-alt-gen-active-ui").hide();
        $("#wp-ai-alt-gen-summary-view").hide();
        $("#wp-ai-alt-gen-bar").css("width", "0%");
        $("#wp-ai-alt-gen-fresh-ui").show();

        // Release target locks across List + Grid
        applyTargetGuard(false);

        if (response.success && response.data) {
          if (response.data.log && response.data.log.length) {
            updateLogDisplay(response.data.log, false);
            $("#wp-ai-alt-gen-log-box").show();
          }

          if (typeof response.data.remaining_count !== "undefined") {
            const count = parseInt(response.data.remaining_count, 10);
            const $countText = $("#wp-ai-alt-gen-fresh-ui p").first();
            const $startBtn = $("#wp-ai-alt-gen-start");

            if ($countText.length) {
              $countText.html(
                `Found <strong>${count}</strong> images matching your target metadata criteria.`,
              );
            }

            $startBtn
              .prop("disabled", count === 0 || !hasActiveTargets())
              .text("Run Bulk Generation in Background");
          }
        }

        checkQueueStatus();
      },
    );
  });

  // 11. ACTION: Reset UI components
  $(document).on("click", "#wp-ai-alt-gen-clear-summary", function (e) {
    e.preventDefault();
    $.post(
      wpAiAltGenData.ajax_url,
      {
        action: "wp_ai_alt_gen_cancel_bulk_queue",
        nonce: wpAiAltGenData.nonce,
      },
      function (response) {
        renderedLogCount = 0;
        $("#wp-ai-alt-gen-log").empty();
        $("#wp-ai-alt-gen-active-ui").hide();
        $("#wp-ai-alt-gen-summary-view").hide();
        $("#wp-ai-alt-gen-log-box").hide();
        $("#wp-ai-alt-gen-bar").css("width", "0%");
        $("#wp-ai-alt-gen-fresh-ui").show();

        applyTargetGuard(false);

        const $startBtn = $("#wp-ai-alt-gen-start");

        if (
          response &&
          response.success &&
          response.data &&
          typeof response.data.remaining_count !== "undefined"
        ) {
          const count = parseInt(response.data.remaining_count, 10);
          const $countText = $("#wp-ai-alt-gen-fresh-ui p").first();
          if ($countText.length) {
            $countText.html(
              `Found <strong>${count}</strong> images matching your target metadata criteria.`,
            );
          }
          $startBtn
            .prop("disabled", count === 0 || !hasActiveTargets())
            .text("Run Bulk Generation in Background");
        } else {
          $startBtn.text("Run Bulk Generation in Background");
        }

        checkQueueStatus();
      },
    );
  });

  // 12. INLINE ENGINE: Start real-time heartbeat polling loop on load
  checkQueueStatus();

  // 13. LIST VIEW: Handle inline row generation with temporary table-wide lockouts
  $(document).on("click", ".wp-ai-single-generate-btn", function (e) {
    e.preventDefault();
    const $btn = $(this);

    if (
      !hasActiveTargets() ||
      $btn.prop("disabled") ||
      $(".wp-ai-single-generate-btn").hasClass("wp-ai-table-locked")
    ) {
      return;
    }

    const $wrapper = $btn.closest(".wp-ai-alt-row-wrapper");
    const imageId = $wrapper.data("image-id");
    const $textContainer = $wrapper.find(".wp-ai-current-alt-text");

    $(".wp-ai-single-generate-btn")
      .addClass("wp-ai-table-locked")
      .prop("disabled", true)
      .css("opacity", "0.5");

    $btn.prop("disabled", true).text("Analyzing...").css("opacity", "1");
    $textContainer.css("opacity", "0.5");

    $.post(
      wpAiAltGenData.ajax_url,
      {
        action: "wp_ai_alt_gen_process_image",
        image_id: imageId,
        nonce: wpAiAltGenData.nonce,
      },
      function (response) {
        $(".wp-ai-single-generate-btn").removeClass("wp-ai-table-locked");

        checkQueueStatus();

        if (response.success && response.data) {
          $textContainer
            .html(`<strong>${response.data.alt_text}</strong>`)
            .css({
              color: "#111213",
              "font-style": "normal",
              opacity: "1",
            });
          $btn.text("Regenerate ✨").addClass("button-secondary");

          if (
            response.data.remaining_credits !== null &&
            response.data.remaining_credits !== undefined
          ) {
            updateKnownCredits(response.data.remaining_credits);
          }
        } else {
          const errorMsg = response.data
            ? response.data.message
            : "Generation Failed";
          alert(errorMsg);
          $btn.text("✨ Generate Alt Text");
          $textContainer.css("opacity", "1");
        }
      },
    );
  });

    // 14. GRID VIEW & SINGLE EDIT SCREEN: Sidebar actions
  $(document).on("click", ".wp-ai-grid-generate-btn", function (e) {
    e.preventDefault();
    const $btn = $(this);

    if (!hasActiveTargets() || $btn.prop("disabled")) return;

    const $wrapper = $btn.closest(".wp-ai-alt-row-wrapper");
    const imageId = $wrapper.data("image-id");
    const $spinner = $wrapper.find(".wp-ai-grid-spinner");
    
    // Find the native WP Media Modal container (Will be empty on post.php)
    const $modal = $wrapper.closest(".attachment-details, .attachment-info, .media-modal-content, .media-frame");
    
    $btn.prop("disabled", true);
    $spinner.show().text("Analyzing image...").css("color", "#646970");
    $wrapper.find(".wp-ai-grid-refresh-notice").remove();
    
    // NUCLEAR OPTION: Destroy any lingering red text from PHP or previous runs
    $('*').filter(function() {
        return $(this).text().includes("Refresh page to view updated metadata") && $(this).children().length === 0;
    }).remove();

    $.post(
      wpAiAltGenData.ajax_url,
      {
        action: "wp_ai_alt_gen_process_image",
        image_id: imageId,
        nonce: wpAiAltGenData.nonce,
      },
      function (response) {
        $spinner.hide();
        if (response.success && response.data) {
          
          // Helper: Fire native DOM events so Backbone.js actually sees the change
          function triggerNativeEvent(element, eventName) {
            const event = new Event(eventName, { bubbles: true, cancelable: true });
            element.dispatchEvent(event);
          }

          let updatedCount = 0;

          // ---------------------------------------------------------
          // CONTEXT A: SINGLE IMAGE EDIT SCREEN (post.php)
          // ---------------------------------------------------------
          // If the #attachment_alt element exists on the page, we are on the single edit screen
          const isSingleEditScreen = document.getElementById('attachment_alt') !== null;
          
          if (isSingleEditScreen) {
              const altEl = document.getElementById('attachment_alt');
              const titleEl = document.getElementById('title');
              const captionEl = document.getElementById('attachment_caption');
              const descEl = document.getElementById('attachment_content');

              if (altEl && response.data.alt_text) {
                  altEl.value = response.data.alt_text;
                  altEl.dispatchEvent(new Event('input', { bubbles: true }));
                  updatedCount++;
              }
              if (titleEl && response.data.title) {
                  titleEl.value = response.data.title;
                  titleEl.dispatchEvent(new Event('input', { bubbles: true }));
                  updatedCount++;
              }
              if (captionEl && response.data.caption) {
                  captionEl.value = response.data.caption;
                  captionEl.dispatchEvent(new Event('input', { bubbles: true }));
                  updatedCount++;
              }
              if (descEl && response.data.description) {
                  descEl.value = response.data.description;
                  if (typeof tinymce !== 'undefined' && tinymce.get('attachment_content')) {
                      tinymce.get('attachment_content').setContent(response.data.description);
                      tinymce.get('attachment_content').save();
                  }
                  descEl.dispatchEvent(new Event('input', { bubbles: true }));
                  updatedCount++;
              }
          } 
          
          // ---------------------------------------------------------
          // CONTEXT B: GRID VIEW MODAL (Backbone.js)
          // ---------------------------------------------------------
          else {
              const fieldsMap = {
                'alt': response.data.alt_text,
                'title': response.data.title,
                'caption': response.data.caption,
                'description': response.data.description
              };

              for (const [setting, value] of Object.entries(fieldsMap)) {
                if (value) {
                  const $input = $modal.find(`[data-setting="${setting}"] input, [data-setting="${setting}"] textarea`);
                  if ($input.length) {
                    const nativeInput = $input[0];
                    nativeInput.value = value;
                    triggerNativeEvent(nativeInput, 'input');
                    triggerNativeEvent(nativeInput, 'change');
                    updatedCount++;
                  }
                }
              }
          }

          // Visual feedback
          $spinner
            .css({ color: "green", display: "inline-block" })
            .text("✓ Applied!");
          setTimeout(() => $spinner.fadeOut(400), 2000);
          
          $btn.text("Regenerate ✨");
          checkQueueStatus();
          
          if (
            response.data.remaining_credits !== null &&
            response.data.remaining_credits !== undefined
          ) {
            updateKnownCredits(response.data.remaining_credits);
          }

          // Update the notice based on whether we successfully updated the fields
          if (updatedCount > 0) {
            $wrapper.append(
              `<span class="wp-ai-grid-refresh-notice" style="display:inline-block; margin-left:10px; font-size:12px; color:#00a32a; font-style:italic; vertical-align:middle;">
                  ✓ Metadata updated!
                </span>`
            );
          } else {
             // Fallback just in case WP changes their DOM structure in a future update
             $wrapper.append(
              `<span class="wp-ai-grid-refresh-notice" style="display:inline-block; margin-left:10px; font-size:12px; color:#d63638; font-style:italic; vertical-align:middle;">
                  ℹ Refresh page to view updated metadata in grid dashboard.
                </span>`
            );
          }
        } else {
          const errorMsg = response.data
            ? response.data.message
            : "Generation Failed";
          alert(errorMsg);
          $btn.text("✨ Generate Alt Text");
          checkQueueStatus();
        }
      },
    );
  });
});
