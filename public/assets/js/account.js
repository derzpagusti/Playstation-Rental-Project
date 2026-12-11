
/*
 * NovaPS - My Account
 * Profil disinkronkan dengan backend PHP.
 */
(function () {
  const API_BASE = "/api";
  const PROFILE_URL = `${API_BASE}/me/profile.php`;

  const form = document.getElementById("profile-form");
  const editButton = document.getElementById("edit-profile");
  const actions = document.getElementById("account-actions");
  const cancelButton = document.getElementById("cancel-field");
  const saveButton = actions.querySelector('[type="submit"]');
  const banner = document.getElementById("edit-banner");
  const toast = document.getElementById("toast");

  const fileInput = document.getElementById("idcard");
  const typeInput = document.getElementById("identity_doc_type");
  const upload = form.querySelector("[data-upload]");
  const preview = upload.querySelector("img");
  const identityStatus = document.getElementById("identity-status");

  const identityBadge = document.getElementById("identity-badge");
  const identityEditButton = document.getElementById("edit-identity");

  const displayName = document.getElementById("profile-display-name");
  const avatar = document.getElementById("profile-avatar");

  const fields = {
    full_name: document.getElementById("fullname"),
    phone: document.getElementById("phone"),
    email: document.getElementById("email"),
    address: document.getElementById("address")
  };

  let profile = null;
  let editing = false;
  let previewUrl = null;

  function notify(message) {
    toast.textContent = message;
    toast.setAttribute("data-open", "");

    setTimeout(() => {
      toast.removeAttribute("data-open");
    }, 3000);
  }

  function revokePreview() {
    if (previewUrl) {
      URL.revokeObjectURL(previewUrl);
      previewUrl = null;
    }
  }

  function displayImage(src) {
    if (src) {
      preview.src = src;

      // Tampilkan preview secara eksplisit
      preview.classList.remove("hidden");
      preview.style.display = "block";
      preview.style.width = "100%";
      preview.style.height = "100%";
      preview.style.objectFit = "contain";

      upload.setAttribute("data-has-image", "");
      upload.style.minHeight = "160px";
    } else {
      preview.removeAttribute("src");

      preview.style.display = "none";
      preview.classList.add("hidden");

      upload.removeAttribute("data-has-image");
      upload.style.minHeight = "";
    }
  }

  function setIdentityBadge(state, label) {
    identityBadge.className = `identity-badge is-${state}`;
    identityBadge.textContent = label;
  }


  function renderIdentityStatus() {
      const states = {
          Missing: {
              state: "missing",
              label: "Not Uploaded",
              message:
                  "Upload your identity document before placing an order."
          },

          Pending: {
              state: "pending",
              label: "Pending Verification",
              message:
                  "Your identity is waiting for admin verification. " +
                  "You can place an order once your identity has been verified."
          },

          Verified: {
              state: "verified",
              label: "Verified",
              message:
                  "Your identity has been verified. " +
                  "You can now place an order."
          },

          Rejected: {
              state: "rejected",
              label: "Rejected",
              message:
                  "Your identity could not be verified. " +
                  "Please correct your information or upload a new document."
          }
      };

      const status =
          states[profile.identity_status] || states.Missing;

      setIdentityBadge(
          status.state,
          status.label
      );

      identityStatus.textContent = status.message;

      const rejected =
          profile.identity_status === "Rejected";

      const rejection =
          document.getElementById("identity-rejection");

      const rejectionReason =
          document.getElementById("identity-rejection-reason");

      rejection.hidden = !rejected;

      rejectionReason.textContent = rejected
          ? profile.identity_reject_reason || ""
          : "";

      identityEditButton.textContent =
          profile.identity_doc_uploaded
              ? "Replace ID Card"
              : "Upload ID Card";
  }
  
  function render() {
      if (!profile) return;

      fields.full_name.value = profile.full_name || "";
      fields.phone.value = profile.phone || "";
      fields.email.value = profile.email || "";
      fields.address.value = profile.address || "";

      typeInput.value = profile.identity_doc_type || "";
      fileInput.value = "";

      revokePreview();

      // Menampilkan kembali gambar identitas dari server.
      if (profile.identity_doc_uploaded) {
          displayImage(`${PROFILE_URL}?image=1&t=${Date.now()}`);
      } else {
          displayImage("");
      }

      renderIdentityStatus();

      const name = profile.full_name || "NovaPS Customer";

      displayName.textContent = name;

      avatar.textContent = name
          .trim()
          .split(/\s+/)
          .slice(0, 2)
          .map(part => Array.from(part)[0] || "")
          .join("")
          .toUpperCase() || "NP";

      // Synchronize the in-memory customer profile.
      const displayProfile = {
          fullname: profile.full_name,
          phone: profile.phone,
          email: profile.email || "",
          address: profile.address || ""
      };

      NovaPS.profile.set(displayProfile);
  }

function setEditing(value, target = "profile") {
    editing = value;

    Object.values(fields).forEach(input => {
        input.readOnly = !editing;
    });

    fileInput.disabled = !editing;
    typeInput.disabled = !editing;

    editButton.hidden = editing;
    identityEditButton.hidden = editing;

    actions.hidden = !editing;
    banner.hidden = !editing;

    banner.textContent = editing
        ? "You can edit your profile and identity document."
        : "";

    form.querySelectorAll("[data-field]").forEach(field => {
        field.toggleAttribute("data-editing", editing);
    });

    if (editing) {
        if (target === "identity") {
            typeInput.focus();
        } else {
            fields.full_name.focus();
        }
    }
}

  async function loadProfile() {
    try {
      const response = await fetch(PROFILE_URL, {
        method: "GET",
        credentials: "same-origin",
        cache: "no-store"
      });

      if (response.status === 401 || response.status === 403) {
        location.replace("/pages/login.php");
        return;
      }

      const result = await response.json();

      if (response.status === 401 || response.status === 403) {
        location.replace("/pages/login.php");
        return;
      }

      if (!response.ok || result.success !== true) {
        throw new Error(result.message || "Failed to load profile.");
      }

      profile = result.data;
      render();
      setEditing(false);

    } catch (error) {
      notify(error.message);
      console.error("Profile load error:", error);
    }
  }

  editButton.addEventListener("click", () => {
    if (!profile) return;
    setEditing(true);
  });

  identityEditButton.addEventListener("click", () => {
    if (!profile || saveButton.disabled) return;

    setEditing(true, "identity");
  });

  cancelButton.addEventListener("click", () => {
    if (saveButton.disabled) return;

    setEditing(false);
    render();
  });

  preview.addEventListener("error", () => {
    if (previewUrl) return;

    // File demo lama mungkin belum tersedia di server.
    displayImage("");

    notify("Identity image unavailable. " + "Please upload a new ID card if necessary.");
  });

  fileInput.addEventListener("change", () => {
      const file = fileInput.files[0];

      revokePreview();

      function restoreIdentityPreview() {
          displayImage(
              profile.identity_doc_uploaded
                  ? `${PROFILE_URL}?image=1&t=${Date.now()}`
                  : ""
          );

          renderIdentityStatus();
      }

      if (!file) {
          restoreIdentityPreview();
          return;
      }

      if (!["image/jpeg", "image/png"].includes(file.type)) {
          notify("Only JPG and PNG files are accepted.");
          fileInput.value = "";

          restoreIdentityPreview();
          return;
      }

      if (file.size === 0 || file.size > 2 * 1024 * 1024) {
          notify("Please choose a valid image of maximum 2 MB.");
          fileInput.value = "";

          restoreIdentityPreview();
          return;
      }

      previewUrl = URL.createObjectURL(file);

      displayImage(previewUrl);

      setIdentityBadge("unsaved", "Unsaved Changes");

      document.getElementById("identity-rejection").hidden = true;

      identityStatus.textContent = "Save your changes to upload the new identity document. " + "Your identity will need to be verified again.";
  });

  form.addEventListener("submit", async event => {
    event.preventDefault();

    if (!editing || !profile || saveButton.disabled) return;

    const name = fields.full_name.value.trim();
    const phone = fields.phone.value.trim();
    const email = fields.email.value.trim();
    const address = fields.address.value.trim();

    if (!name || !phone || !address) {
      notify("Name, phone and address are required.");
      return;
    }

    if (!/^08\d{8,13}$/.test(phone.replace(/[\s-]/g, ""))) {
      notify("Please enter a valid phone number.");
      return;
    }

    if (email && !fields.email.checkValidity()) {
      notify("Please enter a valid email address.");
      return;
    }

    const file = fileInput.files[0];

    if (file && !typeInput.value) {
      notify("Select the identity document type first.");
      return;
    }

    const data = new FormData();

    data.append("full_name", name);
    data.append("phone", phone);
    data.append("email", email);
    data.append("address", address);
    data.append("identity_doc_type", typeInput.value);

    if (file) {
      data.append("identity_doc", file);
    }

    saveButton.disabled = true;
    cancelButton.disabled = true;
    saveButton.textContent = "Saving...";

    try {
      const response = await fetch(PROFILE_URL, {
        method: "POST",
        credentials: "same-origin",
        body: data
      });

      const result = await response.json();

      if (!response.ok || result.success !== true) {
        throw new Error(result.message || "Failed to update profile.");
      }

      profile = result.data;

      setEditing(false);
      render();
      notify("Profile successfully updated.");

    } catch (error) {
      notify(error.message);
      console.error("Profile save error:", error);

    } finally {
      saveButton.disabled = false;
      cancelButton.disabled = false;
      saveButton.textContent = "Save Changes";
    }
  });

  function initializeProfile() {
    const initialProfile = document.getElementById("initial-profile");

    if (!initialProfile) {
      loadProfile();
      return;
    }

    try {
      const data = JSON.parse(initialProfile.textContent);

      if (!data || !data.user_id) {
        throw new Error("Invalid initial profile");
      }

      profile = data;

      render();
      setEditing(false);

    } catch (error) {
      console.error("Initial profile error:", error);
      loadProfile();
    }
  }

  initializeProfile();
})();
