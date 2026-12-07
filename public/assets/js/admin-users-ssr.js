
(() => {
  "use strict";

  const $ = id => document.getElementById(id);

  const search = $("search-users");
  const tbody = $("users-body");
  const message = $("users-message");
  const modal = $("userModal");

  let page = 1;
  let totalPages = 1;
  let requestVersion = 0;
  let searchTimer = null;
  let lastFocused = null;
  let activeUser = null;
  let identityVersion = "";
  let identityObjectUrl = null;
  let identityRequestVersion = 0;
  let identitySubmitting = false;

  const PAGE_SIZE = 20;

  function cell(value) {
    const td = document.createElement("td");
    td.textContent = String(value ?? "—");
    return td;
  }

  function identityStatus(user) {
      switch (user.identity_status) {

          case "Verified":
              return ["Verified", "users-verified"];

          case "Pending":
              return ["Pending", "users-pending"];

          case "Rejected":
              return ["Rejected", "users-rejected"];

          default:
              return ["Not Uploaded", "users-missing"];
      }
  }

  function detailLine(label, value) {
    const dt = document.createElement("dt");
    const dd = document.createElement("dd");

    dt.textContent = label;
    dd.textContent = String(value ?? "—");

    $("user-detail").append(dt, dd);
  }

    function clearIdentityPreview() {
      const preview = $("identity-preview");

      preview.hidden = true;
      preview.removeAttribute("src");

      if (identityObjectUrl) {
          URL.revokeObjectURL(identityObjectUrl);
          identityObjectUrl = null;
      }

      identityVersion = "";
  }

  function showIdentityError(text = "") {
      const error = $("identity-review-error");

      error.textContent = text;
      error.hidden = text === "";
  }

  function resetIdentityReview() {
      identityRequestVersion++;

      clearIdentityPreview();
      showIdentityError();

      $("identity-confirmed").checked = false;
      $("identity-reject-reason").value = "";

      $("identity-review-actions").hidden = true;
      $("identity-reject-form").hidden = true;

      $("identity-document-message").textContent = "";

      updateIdentityButtons();
  }

  function updateIdentityButtons() {
      const ready =
          activeUser?.identity_status === "Pending" &&
          Boolean(identityVersion) &&
          !identitySubmitting;

      const rejecting =
          !$("identity-reject-form").hidden;

      const reason =
          $("identity-reject-reason").value.trim();

      $("identity-confirmed").disabled =
          !ready || rejecting;

      $("approve-identity").disabled =
          !ready ||
          rejecting ||
          !$("identity-confirmed").checked;

      $("reject-identity").disabled =
          !ready || rejecting;

      $("identity-reject-reason").disabled =
          !ready;

      $("confirm-identity-reject").disabled =
          !ready ||
          reason.length < 5 ||
          reason.length > 255;

      $("cancel-identity-reject").disabled =
          identitySubmitting;

      $("close-user-modal").disabled =
          identitySubmitting;

      $("close-user-bottom").disabled =
          identitySubmitting;
  }


  async function loadIdentityDocument(user) {
      const version = ++identityRequestVersion;

      const preview = $("identity-preview");
      const documentMessage = $("identity-document-message");

      clearIdentityPreview();
      showIdentityError();

      if (!user.has_identity_doc) {
          documentMessage.textContent =
              "No identity document uploaded.";

          return;
      }

      documentMessage.textContent =
          "Loading identity document...";

      try {
          const response = await fetch(
              `/api/admin/users/identity-document.php?user_id=${encodeURIComponent(user.user_id)}`,
              {
                  credentials: "same-origin",
                  cache: "no-store"
              }
          );

          if (
              response.status === 401 ||
              response.status === 403
          ) {
              location.replace("/admin/login.php");
              return;
          }

          if (!response.ok) {
              throw new Error(
                  "Unable to load identity document."
              );
          }

          const documentVersion =
              response.headers.get("X-Identity-Version");

          if (
              !documentVersion ||
              !/^[a-f0-9]{64}$/.test(documentVersion)
          ) {
              throw new Error(
                  "Invalid identity document version."
              );
          }

          const blob = await response.blob();

          if (
              !["image/jpeg", "image/png"].includes(blob.type) ||
              blob.size === 0
          ) {
              throw new Error(
                  "Invalid identity image."
              );
          }

          if (
              version !== identityRequestVersion ||
              modal.hidden
          ) {
              return;
          }

          const objectUrl = URL.createObjectURL(blob);

          identityObjectUrl = objectUrl;
          preview.src = objectUrl;

          // Pastikan gambar benar-benar bisa dibaca.
          await preview.decode();

          if (
              version !== identityRequestVersion ||
              modal.hidden
          ) {
              return;
          }

          identityVersion = documentVersion;

          preview.hidden = false;
          documentMessage.textContent = "";

          $("identity-review-actions").hidden =
              user.identity_status !== "Pending";

          updateIdentityButtons();

      } catch (error) {
          if (version !== identityRequestVersion) {
              return;
          }

          clearIdentityPreview();

          documentMessage.textContent =
              error.message;

          $("identity-review-actions").hidden = true;

          updateIdentityButtons();
      }
  }

  function closeModal() {
      if (identitySubmitting) return;

      resetIdentityReview();

      activeUser = null;

      modal.hidden = true;

      lastFocused?.focus();
  }


  function openModal(user) {
      if (identitySubmitting) return;

      lastFocused = document.activeElement;

      activeUser = user;

      resetIdentityReview();

      $("user-detail").replaceChildren();

      const [identity] = identityStatus(user);

      detailLine("User ID", user.user_id);
      detailLine("Name", user.full_name);
      detailLine("Email", user.email || "—");
      detailLine("WhatsApp", user.phone || "—");
      detailLine("Address", user.address || "—");

      detailLine(
          "Identity Type",
          user.identity_doc_type || "—"
      );

      detailLine("Identity Status", identity);

      if (user.identity_status === "Rejected") {
          detailLine(
              "Rejection Reason",
              user.identity_reject_reason || "—"
          );
      }

      if (user.identity_status === "Verified") {

          const verifiedAt = user.identity_verified_at
              ? new Date(
                  user.identity_verified_at
              ).toLocaleString("id-ID", {
                  timeZone: "Asia/Jakarta"
              })
              : "—";

          detailLine("Verified At", verifiedAt);

          detailLine(
              "Verified By (User ID)",
              user.identity_verified_by ?? "—"
          );
      }

      detailLine("Total Orders", user.total_orders);
      detailLine("Completed Orders", user.completed_orders);

      modal.hidden = false;

      $("close-user-modal").focus();

      loadIdentityDocument(user);
  }

  function renderRows(users) {
    tbody.replaceChildren();

    for (const user of users) {
      const row = document.createElement("tr");

      row.appendChild(cell(user.full_name));
      row.appendChild(cell(user.email || "—"));
      row.appendChild(cell(user.phone || "—"));
      row.appendChild(cell(user.total_orders));

      const statusCell = cell("");
      const badge = document.createElement("span");
      const [label, className] = identityStatus(user);

      badge.className = `users-badge ${className}`;
      badge.textContent = label;
      statusCell.appendChild(badge);
      row.appendChild(statusCell);

      const actionCell = cell("");
      const button = document.createElement("button");

      button.type = "button";
      button.className = "users-btn";
      button.textContent = user.identity_status === "Pending" ? "Review" : "Detail";
      button.addEventListener("click", () => openModal(user));

      actionCell.appendChild(button);
      row.appendChild(actionCell);

      tbody.appendChild(row);
    }

    $("users-empty").hidden = users.length !== 0;
  }

  async function submitIdentityDecision(decision) {
      if (
          identitySubmitting ||
          !activeUser ||
          activeUser.identity_status !== "Pending" ||
          !identityVersion
      ) {
          return;
      }

      const confirmed =
          $("identity-confirmed").checked;

      const reason =
          $("identity-reject-reason").value.trim();

      if (decision === "approve" && !confirmed) {
          return;
      }

      if (
          decision === "reject" &&
          (reason.length < 5 || reason.length > 255)
      ) {
          return;
      }

      const payload = {
          user_id: activeUser.user_id,
          decision,
          document_version: identityVersion,
          identity_confirmed: confirmed
      };

      if (decision === "reject") {
          payload.reason = reason;
      }

      identitySubmitting = true;

      showIdentityError();
      updateIdentityButtons();

      const button = decision === "approve"
          ? $("approve-identity")
          : $("confirm-identity-reject");

      const originalText = button.textContent;

      button.textContent = "Processing...";

      let success = false;

      try {
          const response = await fetch(
              "/api/admin/users/identity-decision.php",
              {
                  method: "POST",
                  credentials: "same-origin",
                  cache: "no-store",
                  headers: {
                      "Content-Type": "application/json"
                  },
                  body: JSON.stringify(payload)
              }
          );

          if (
              response.status === 401 ||
              response.status === 403
          ) {
              location.replace("/admin/login.php");
              return;
          }

          const result = await response.json();

          if (!response.ok || result.success !== true) {

              if (response.status === 409) {
                  identityVersion = "";

                  $("identity-review-actions").hidden = true;

                  await loadUsers();
              }

              throw new Error(
                  result.message ||
                  "Failed to update identity status."
              );
          }

          success = true;

      } catch (error) {
          showIdentityError(error.message);

      } finally {
          identitySubmitting = false;

          button.textContent = originalText;

          updateIdentityButtons();
      }

      if (success) {
          closeModal();

          page = 1;

          await loadUsers();

          message.textContent = decision === "approve"
              ? "Customer identity verified successfully."
              : "Customer identity rejected successfully.";
      }
  }

  async function loadUsers() {
    const version = ++requestVersion;

    $("refresh-users").disabled = true;
    message.textContent = "Loading customers...";

    try {
      const params = new URLSearchParams({
        page: String(page),
        per_page: String(PAGE_SIZE),
        search: search.value.trim(),
        identity_status: $("identity-filter").value
      });

      const response = await fetch(
        `/api/admin/users/list.php?${params}`,
        {
          credentials: "same-origin",
          cache: "no-store"
        }
      );

      if (response.status === 401 || response.status === 403) {
        location.replace("/admin/login.php");
        return;
      }

      const result = await response.json();

      if (!response.ok || result.success !== true) {
        throw new Error(
          result.message || "Gagal mengambil data customer"
        );
      }

      // Abaikan respons request lama.
      if (version !== requestVersion) return;

      page = Number(result.meta.page);
      totalPages = Number(result.meta.total_pages);

      const users = Array.isArray(result.data)
        ? result.data
        : [];

      renderRows(users);

      $("users-count").textContent =
        `${result.meta.total} customer ditemukan`;

      $("users-page").textContent =
        `Page ${page} of ${totalPages}`;

      $("users-prev").disabled = page <= 1;
      $("users-next").disabled = page >= totalPages;

      message.textContent =
        `Menampilkan ${users.length} customer`;

    } catch (error) {
      if (version !== requestVersion) return;

      tbody.replaceChildren();
      $("users-empty").hidden = true;
      message.textContent = error.message;
      $("users-count").textContent = "Gagal memuat data";

    } finally {
      if (version === requestVersion) {
        $("refresh-users").disabled = false;
      }
    }
  }

  // Debounce pencarian agar tidak mengirim request
  // pada setiap karakter yang diketik.
  search.addEventListener("input", () => {
    clearTimeout(searchTimer);
    page = 1;
    searchTimer = setTimeout(loadUsers, 350);
  });

  $("refresh-users").addEventListener("click", loadUsers);

  $("users-prev").addEventListener("click", () => {
    if (page <= 1) return;
    page--;
    loadUsers();
  });

  $("users-next").addEventListener("click", () => {
    if (page >= totalPages) return;
    page++;
    loadUsers();
  });

  $("close-user-modal").addEventListener("click", closeModal);
  $("close-user-bottom").addEventListener("click", closeModal);

  modal.addEventListener("click", event => {
    if (event.target === modal) closeModal();
  });

  document.addEventListener("keydown", event => {
    if (event.key === "Escape" && !modal.hidden) {
      closeModal();
    }
  });

  $("identity-confirmed").addEventListener(
    "change",
    updateIdentityButtons
  );

  $("identity-reject-reason").addEventListener(
      "input",
      updateIdentityButtons
  );

  $("approve-identity").addEventListener(
      "click",
      () => submitIdentityDecision("approve")
  );

  $("reject-identity").addEventListener(
      "click",
      () => {
          if (identitySubmitting) return;

          $("identity-reject-form").hidden = false;

          $("identity-reject-reason").focus();

          updateIdentityButtons();
      }
  );

  $("cancel-identity-reject").addEventListener(
      "click",
      () => {
          if (identitySubmitting) return;

          $("identity-reject-form").hidden = true;
          $("identity-reject-reason").value = "";

          updateIdentityButtons();
      }
  );

  $("confirm-identity-reject").addEventListener(
      "click",
      () => submitIdentityDecision("reject")
  );

  $("identity-filter").addEventListener(
      "change",
      () => {
          clearTimeout(searchTimer);

          page = 1;

          loadUsers();
      }
  );

  // Header bersama NovaPS.
  const adminButton = $("adminBtn");

  adminButton?.addEventListener("click", () => {
    const wrapper = adminButton.parentElement;
    const isOpen = wrapper.hasAttribute("data-open");

    wrapper.toggleAttribute("data-open", !isOpen);
    adminButton.setAttribute(
      "aria-expanded",
      String(!isOpen)
    );
  });

  $("adminLogout")?.addEventListener("click", async () => {
    try {
      const response = await fetch("/api/admin/logout.php", {
        method: "POST",
        credentials: "same-origin",
        cache: "no-store"
      });

      if (!response.ok) {
        throw new Error("Logout gagal");
      }

      location.replace("/admin/login.php");
    } catch (error) {
      await Popup.error(error.message, "Logout Failed");
    }
  });

  loadUsers();
})();
