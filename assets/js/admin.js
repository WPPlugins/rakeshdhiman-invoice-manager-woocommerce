jQuery(function ($) {
  var mediaConfig = window.wcdiAdminMedia || {};

  $(".wcdi-media-button").on("click", function (event) {
    event.preventDefault();

    var button = $(this);
    var target = $(button.data("target"));
    var idField = button.data("id-target") ? $(button.data("id-target")) : null;
    var frame = wp.media({
      title: mediaConfig.selectTitle || "Select image",
      button: {
        text: mediaConfig.useImage || "Use image",
      },
      multiple: false,
    });

    frame.on("select", function () {
      var attachment = frame.state().get("selection").first().toJSON();
      target.val(attachment.url).trigger("change");
      // Store attachment ID so URL can be re-resolved if site domain changes.
      if (idField) {
        idField.val(attachment.id);
      }
    });

    frame.open();
  });

  document.querySelectorAll(".wcdi-card").forEach(function (card) {
    var title = card.querySelector(":scope > .wcdi-card-title");
    if (!title) {
      return;
    }

    var body = document.createElement("div");
    body.className = "wcdi-card-body";

    while (title.nextSibling) {
      body.appendChild(title.nextSibling);
    }

    card.appendChild(body);
    card.classList.add("is-open");
    title.setAttribute("role", "button");
    title.setAttribute("tabindex", "0");
    title.setAttribute("aria-expanded", "true");

    function toggle() {
      var open = card.classList.toggle("is-open");
      title.setAttribute("aria-expanded", open ? "true" : "false");
    }

    title.addEventListener("click", toggle);
    title.addEventListener("keydown", function (event) {
      if (event.key === "Enter" || event.key === " ") {
        event.preventDefault();
        toggle();
      }
    });
  });
});
