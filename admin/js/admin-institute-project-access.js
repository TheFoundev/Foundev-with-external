
/* =========================================================
   FOUNDEV ADMIN
   INSTITUTE PROJECT ACCESS
   File: admin/js/admin-institute-project-access.js

   API:
   ../backend/api/admin/institute-project-access.php

   GET:
   ?action=bootstrap
   ?action=details&institution_id=ID

   POST:
   {
       action: "save",
       institution_id: ID,
       project_ids: [1, 2, 3]
   }
========================================================= */

(() => {
    "use strict";

    const API_URL =
        "../backend/api/admin/institute-project-access.php";

    const state = {
        institutions: [],
        projects: [],
        selectedInstitutionId: null,

        // Current selection in the UI.
        selectedProjectIds: new Set(),

        // Selection originally loaded from the database.
        originalProjectIds: new Set(),

        isLoading: false,
        isSaving: false,
        requestVersion: 0,
        toastTimer: null
    };

    const elements = {};

    /* =====================================================
       INITIALIZATION
    ===================================================== */

    document.addEventListener("DOMContentLoaded", init);

    function init() {
        cacheElements();
        bindEvents();
        loadInitialData();
    }

    function cacheElements() {
        const ids = [
            "access-total-institutions",
            "access-total-projects",
            "access-total-assignments",

            "access-institution-select",
            "access-institution-info",
            "access-selected-name",
            "access-selected-email",

            "access-selected-count",

            "access-project-search",
            "access-domain-filter",
            "access-type-filter",
            "access-difficulty-filter",

            "access-select-all",
            "access-clear-selection",

            "access-project-result-count",
            "access-project-list",

            "access-reset-button",
            "access-save-button",

            "admin-toast-container"
        ];

        ids.forEach(id => {
            elements[id] = document.getElementById(id);
        });
    }

    function bindEvents() {
        elements["access-institution-select"]
            ?.addEventListener("change", handleInstitutionChange);

        elements["access-project-search"]
            ?.addEventListener("input", renderProjects);

        elements["access-domain-filter"]
            ?.addEventListener("change", renderProjects);

        elements["access-type-filter"]
            ?.addEventListener("change", renderProjects);

        elements["access-difficulty-filter"]
            ?.addEventListener("change", renderProjects);

        elements["access-project-list"]
            ?.addEventListener("change", handleProjectCheckboxChange);

        elements["access-project-list"]
            ?.addEventListener("click", handleProjectCardClick);

        elements["access-select-all"]
            ?.addEventListener("click", selectAllVisible);

        elements["access-clear-selection"]
            ?.addEventListener("click", clearSelection);

        elements["access-reset-button"]
            ?.addEventListener("click", resetChanges);

        elements["access-save-button"]
            ?.addEventListener("click", saveAssignments);
    }

    /* =====================================================
       API
    ===================================================== */

    async function apiRequest(method = "GET", payload = null, query = "") {
        const url = query
            ? `${API_URL}?${query}`
            : API_URL;

        const options = {
            method,
            credentials: "same-origin",
            headers: {
                "Accept": "application/json"
            }
        };

        if (payload) {
            options.headers["Content-Type"] = "application/json";
            options.body = JSON.stringify(payload);
        }

        const response = await fetch(url, options);

        if (response.status === 401 || response.status === 403) {
            window.location.href = "login.html";
            throw new Error("Your admin session has expired.");
        }

        let result;

        try {
            result = await response.json();
        } catch {
            throw new Error(
                "The server returned an invalid response."
            );
        }

        if (!response.ok || result.success === false) {
            throw new Error(
                result.message ||
                result.error ||
                "Unable to complete the request."
            );
        }

        return result;
    }

    function getResponseData(result) {
        return result.data || result;
    }

    /* =====================================================
       INITIAL DATA
    ===================================================== */

    async function loadInitialData() {
        renderLoading(
            "Loading institutions and published projects..."
        );

        try {
            const result = await apiRequest(
                "GET",
                null,
                "action=bootstrap"
            );

            const data = getResponseData(result);

            state.institutions = Array.isArray(data.institutions)
                ? data.institutions
                : [];

            state.projects = Array.isArray(data.projects)
                ? data.projects
                : [];

            populateInstitutionSelector();
            populateDomainFilter();

            updateSummary(data.summary || {});

            if (state.institutions.length === 0) {
                renderEmpty(
                    "No approved institutions found",
                    "Approved institutions will appear here when they are eligible for project assignments."
                );
                return;
            }

            enableProjectControls(false);

            renderEmpty(
                "Select an institution first",
                "Choose an institution above to view and manage its project access."
            );

        } catch (error) {
            console.error("Initial project access error:", error);

            renderEmpty(
                "Unable to load project access",
                error.message
            );

            showToast(error.message, "error");
        }
    }

    /* =====================================================
       INSTITUTION SELECTOR
    ===================================================== */

    function populateInstitutionSelector() {
        const select = elements["access-institution-select"];

        if (!select) return;

        select.innerHTML = `
            <option value="">Select an approved institution</option>
            ${state.institutions.map(institution => `
                <option value="${escapeHTML(institution.id)}">
                    ${escapeHTML(getInstitutionName(institution))}
                </option>
            `).join("")}
        `;

        select.disabled = false;
    }

    function getInstitutionName(institution) {
        return institution.display_name ||
            institution.official_name ||
            `Institution #${institution.id}`;
    }

    async function handleInstitutionChange() {
        const select = elements["access-institution-select"];

        const institutionId = select?.value;

        if (!institutionId) {
            state.selectedInstitutionId = null;
            state.selectedProjectIds.clear();
            state.originalProjectIds.clear();

            clearInstitutionInfo();
            enableProjectControls(false);
            updateSelectionSummary();
            renderEmpty(
                "Select an institution first",
                "Choose an institution above to view and manage its project access."
            );

            return;
        }

        await loadInstitutionAssignments(institutionId);
    }

    async function loadInstitutionAssignments(institutionId) {
        if (state.isSaving) return;

        const institution = state.institutions.find(
            item => String(item.id) === String(institutionId)
        );

        if (!institution) {
            showToast("Institution not found.", "error");
            return;
        }

        const currentRequest = ++state.requestVersion;

        state.selectedInstitutionId = String(institutionId);

        state.selectedProjectIds.clear();
        state.originalProjectIds.clear();

        updateInstitutionInfo(institution);
        enableProjectControls(false);

        renderLoading("Loading institution project assignments...");

        try {
            const result = await apiRequest(
                "GET",
                null,
                `action=details&institution_id=${encodeURIComponent(institutionId)}`
            );

            // Ignore an older response if another institution was selected.
            if (currentRequest !== state.requestVersion) return;

            const data = getResponseData(result);

            if (Array.isArray(data.projects)) {
                state.projects = data.projects;
                populateDomainFilter();
            }

            const assignments = Array.isArray(data.assignments)
                ? data.assignments
                : [];

            const assignedIds = assignments
                .filter(assignment => {
                    return Number(assignment.is_active) === 1;
                })
                .map(assignment => String(
                    assignment.project_id ?? assignment.id
                ));

            state.originalProjectIds = new Set(assignedIds);
            state.selectedProjectIds = new Set(assignedIds);

            enableProjectControls(true);

            renderProjects();
            updateSelectionSummary();
            updateDirtyState();

        } catch (error) {
            if (currentRequest !== state.requestVersion) return;

            console.error("Institution assignment error:", error);

            renderEmpty(
                "Unable to load assignments",
                error.message
            );

            showToast(error.message, "error");
        }
    }

    function updateInstitutionInfo(institution) {
        const info = elements["access-institution-info"];

        if (info) {
            info.hidden = false;
        }

        setText(
            "access-selected-name",
            getInstitutionName(institution)
        );

        setText(
            "access-selected-email",
            institution.official_email || "No email available"
        );
    }

    function clearInstitutionInfo() {
        const info = elements["access-institution-info"];

        if (info) {
            info.hidden = true;
        }

        setText("access-selected-name", "—");
        setText("access-selected-email", "—");
    }

    /* =====================================================
       DOMAIN FILTER
    ===================================================== */

    function populateDomainFilter() {
        const select = elements["access-domain-filter"];

        if (!select) return;

        const currentValue = select.value;

        const domains = [
            ...new Set(
                state.projects
                    .map(project => project.domain)
                    .filter(Boolean)
            )
        ].sort((a, b) => a.localeCompare(b));

        select.innerHTML = `
            <option value="">All domains</option>
            ${domains.map(domain => `
                <option value="${escapeHTML(domain)}">
                    ${escapeHTML(domain)}
                </option>
            `).join("")}
        `;

        if (domains.includes(currentValue)) {
            select.value = currentValue;
        }
    }

    /* =====================================================
       PROJECT FILTERING
    ===================================================== */

    function getVisibleProjects() {
        const search = (
            elements["access-project-search"]?.value || ""
        ).trim().toLowerCase();

        const domain = elements["access-domain-filter"]?.value || "";
        const type = elements["access-type-filter"]?.value || "";
        const difficulty =
            elements["access-difficulty-filter"]?.value || "";

        return state.projects.filter(project => {
            const searchableText = [
                project.title,
                project.description,
                project.domain,
                project.project_type,
                project.difficulty_level
            ]
                .filter(Boolean)
                .join(" ")
                .toLowerCase();

            if (search && !searchableText.includes(search)) {
                return false;
            }

            if (domain && project.domain !== domain) {
                return false;
            }

            if (type && project.project_type !== type) {
                return false;
            }

            if (difficulty && project.difficulty_level !== difficulty) {
                return false;
            }

            // The API should return published projects only.
            if (project.status && project.status !== "published") {
                return false;
            }

            return true;
        });
    }

    /* =====================================================
       RENDER PROJECTS
    ===================================================== */

    function renderProjects() {
        const container = elements["access-project-list"];

        if (!container) return;

        if (!state.selectedInstitutionId) {
            renderEmpty(
                "Select an institution first",
                "Choose an institution to manage its project assignments."
            );
            return;
        }

        const visibleProjects = getVisibleProjects();

        if (visibleProjects.length === 0) {
            container.innerHTML = `
                <div class="institute-access-empty">
                    <strong>No projects found</strong>
                    <p>
                        Try changing your search or filter settings.
                    </p>
                </div>
            `;

            updateResultCount(0);
            return;
        }

        container.innerHTML = visibleProjects
            .map(project => renderProjectCard(project))
            .join("");

        updateResultCount(visibleProjects.length);
    }

    function renderProjectCard(project) {
        const projectId = String(project.id);

        const isSelected =
            state.selectedProjectIds.has(projectId);

        const projectType = project.project_type || "";
        const difficulty = project.difficulty_level || "";

        return `
            <label class="institute-access-project-item ${isSelected ? "is-selected" : ""}"
                   data-project-id="${escapeHTML(projectId)}">

                <span class="institute-access-project-checkbox">
                    <input
                        type="checkbox"
                        class="access-project-checkbox"
                        value="${escapeHTML(projectId)}"
                        ${isSelected ? "checked" : ""}
                        aria-label="Assign ${escapeHTML(project.title)}"
                    >
                </span>

                <span class="institute-access-project-copy">

                    <span class="institute-access-project-heading">
                        <strong>${escapeHTML(project.title || "Untitled Project")}</strong>
                    </span>

                    <span class="institute-access-project-domain">
                        ${escapeHTML(project.domain || "Uncategorized")}
                    </span>

                    <span class="institute-access-project-description">
                        ${escapeHTML(project.description || "No description available.")}
                    </span>

                    <span class="institute-access-project-tags">
                        ${projectType ? `
                            <span class="institute-access-project-tag ${projectType === "mini" ? "is-mini" : projectType === "major" ? "is-major" : ""}">
                                ${escapeHTML(formatLabel(projectType))}
                            </span>
                        ` : ""}

                        ${difficulty ? `
                            <span class="institute-access-project-tag is-${escapeHTML(difficulty)}">
                                ${escapeHTML(formatLabel(difficulty))}
                            </span>
                        ` : ""}
                    </span>

                </span>

            </label>
        `;
    }

    function renderEmpty(title, description) {
        const container = elements["access-project-list"];

        if (!container) return;

        container.innerHTML = `
            <div class="institute-access-empty">
                <strong>${escapeHTML(title)}</strong>
                <p>${escapeHTML(description)}</p>
            </div>
        `;

        updateResultCount(0);
    }

    function renderLoading(message) {
        const container = elements["access-project-list"];

        if (!container) return;

        container.innerHTML = `
            <div class="institute-access-loading">
                <span class="institute-access-spinner"></span>
                <span>${escapeHTML(message)}</span>
            </div>
        `;

        updateResultCount(0);
    }

    function updateResultCount(count) {
        setText(
            "access-project-result-count",
            `${count} ${count === 1 ? "project" : "projects"} shown`
        );
    }

    /* =====================================================
       PROJECT SELECTION
    ===================================================== */

    function handleProjectCheckboxChange(event) {
        const checkbox = event.target.closest(
            ".access-project-checkbox"
        );

        if (!checkbox) return;

        const projectId = String(checkbox.value);

        if (checkbox.checked) {
            state.selectedProjectIds.add(projectId);
        } else {
            state.selectedProjectIds.delete(projectId);
        }

        const card = checkbox.closest(
            ".institute-access-project-item"
        );

        card?.classList.toggle(
            "is-selected",
            checkbox.checked
        );

        updateSelectionSummary();
        updateDirtyState();
    }

    function handleProjectCardClick(event) {
        // Native checkbox changes are handled by the change event.
        // This handler intentionally does not toggle the selection.
        if (event.target.closest("input")) return;
    }

    function selectAllVisible() {
        if (!state.selectedInstitutionId) return;

        const visibleProjects = getVisibleProjects();

        visibleProjects.forEach(project => {
            state.selectedProjectIds.add(String(project.id));
        });

        renderProjects();
        updateSelectionSummary();
        updateDirtyState();
    }

    function clearSelection() {
        if (!state.selectedInstitutionId) return;

        // Clear the complete selection, including filtered-out projects.
        state.selectedProjectIds.clear();

        renderProjects();
        updateSelectionSummary();
        updateDirtyState();
    }

    function resetChanges() {
        if (!state.selectedInstitutionId || state.isSaving) return;

        state.selectedProjectIds = new Set(
            state.originalProjectIds
        );

        renderProjects();
        updateSelectionSummary();
        updateDirtyState();

        showToast("Unsaved changes have been reset.", "success");
    }

    /* =====================================================
       SUMMARY AND DIRTY STATE
    ===================================================== */

    function updateSelectionSummary() {
        setText(
            "access-selected-count",
            state.selectedProjectIds.size
        );
    }

    function hasUnsavedChanges() {
        if (
            state.selectedProjectIds.size !==
            state.originalProjectIds.size
        ) {
            return true;
        }

        for (const id of state.selectedProjectIds) {
            if (!state.originalProjectIds.has(id)) {
                return true;
            }
        }

        return false;
    }

    function updateDirtyState() {
        const dirty = hasUnsavedChanges();

        const saveButton = elements["access-save-button"];
        const resetButton = elements["access-reset-button"];

        if (saveButton) {
            saveButton.disabled =
                !state.selectedInstitutionId ||
                !dirty ||
                state.isSaving;
        }

        if (resetButton) {
            resetButton.disabled =
                !state.selectedInstitutionId ||
                !dirty ||
                state.isSaving;
        }
    }

    /* =====================================================
       ENABLE / DISABLE CONTROLS
    ===================================================== */

    function enableProjectControls(enabled) {
        const ids = [
            "access-project-search",
            "access-domain-filter",
            "access-type-filter",
            "access-difficulty-filter",
            "access-select-all",
            "access-clear-selection"
        ];

        ids.forEach(id => {
            if (elements[id]) {
                elements[id].disabled = !enabled;
            }
        });

        if (!enabled) {
            if (elements["access-save-button"]) {
                elements["access-save-button"].disabled = true;
            }

            if (elements["access-reset-button"]) {
                elements["access-reset-button"].disabled = true;
            }
        }
    }

    function setSavingState(saving) {
        state.isSaving = saving;

        const saveButton = elements["access-save-button"];
        const resetButton = elements["access-reset-button"];
        const institutionSelect =
            elements["access-institution-select"];

        if (saveButton) {
            saveButton.disabled = saving || !hasUnsavedChanges();

            saveButton.textContent = saving
                ? "Saving assignments..."
                : "Save project access";
        }

        if (resetButton) {
            resetButton.disabled = saving || !hasUnsavedChanges();
        }

        if (institutionSelect) {
            institutionSelect.disabled = saving;
        }

        enableProjectControls(Boolean(state.selectedInstitutionId));

        if (saving) {
            if (saveButton) saveButton.disabled = true;
            if (resetButton) resetButton.disabled = true;
            if (institutionSelect) institutionSelect.disabled = true;
        }
    }

    /* =====================================================
       SAVE ASSIGNMENTS
    ===================================================== */

    async function saveAssignments() {
        if (
            !state.selectedInstitutionId ||
            state.isSaving ||
            !hasUnsavedChanges()
        ) {
            return;
        }

        const institutionId = state.selectedInstitutionId;

        const projectIds = [...state.selectedProjectIds]
            .map(Number)
            .filter(id => Number.isSafeInteger(id) && id > 0);

        const confirmed = window.confirm(
            `Save access for ${projectIds.length} selected project(s) for this institution?`
        );

        if (!confirmed) return;

        setSavingState(true);

        try {
            await apiRequest("POST", {
                action: "save",
                institution_id: Number(institutionId),
                project_ids: projectIds
            });

            state.originalProjectIds = new Set(
                state.selectedProjectIds
            );

            updateSelectionSummary();
            updateDirtyState();

            showToast(
                "Institution project access saved successfully.",
                "success"
            );

            // Refresh the summary from the server.
            await refreshSummary();

        } catch (error) {
            console.error("Save assignments error:", error);

            showToast(
                error.message || "Unable to save project assignments.",
                "error"
            );

        } finally {
            setSavingState(false);
            updateDirtyState();
        }
    }

    /* =====================================================
       SUMMARY REFRESH
    ===================================================== */

    async function refreshSummary() {
        try {
            const result = await apiRequest(
                "GET",
                null,
                "action=bootstrap"
            );

            const data = getResponseData(result);

            updateSummary(data.summary || {});

        } catch (error) {
            console.warn("Summary refresh failed:", error);
        }
    }

    function updateSummary(summary) {
        setText(
            "access-total-institutions",
            summary.total_institutions ?? state.institutions.length
        );

        setText(
            "access-total-projects",
            summary.total_projects ?? state.projects.length
        );

        setText(
            "access-total-assignments",
            summary.total_assignments ?? "—"
        );
    }

    /* =====================================================
       TOAST NOTIFICATIONS
    ===================================================== */

    function showToast(message, type = "success") {
        const container = elements["admin-toast-container"];

        if (!container) {
            console.log(`[${type}] ${message}`);
            return;
        }

        if (state.toastTimer) {
            clearTimeout(state.toastTimer);
        }

        container.innerHTML = `
            <div class="admin-toast pricing-toast ${type}">
                <span>${escapeHTML(message)}</span>
                <button type="button"
                        class="pricing-toast-close"
                        aria-label="Close notification">
                    &times;
                </button>
            </div>
        `;

        const toast = container.querySelector(".pricing-toast");

        container.querySelector(".pricing-toast-close")
            ?.addEventListener("click", () => {
                toast?.remove();
            });

        state.toastTimer = setTimeout(() => {
            toast?.remove();
        }, 4500);
    }

    /* =====================================================
       HELPERS
    ===================================================== */

    function setText(id, value) {
        const element = elements[id];

        if (element) {
            element.textContent = String(value ?? "");
        }
    }

    function formatLabel(value) {
        return String(value)
            .replace(/[_-]+/g, " ")
            .replace(/\b\w/g, character => character.toUpperCase());
    }

    function escapeHTML(value) {
        return String(value ?? "").replace(/[&<>"']/g, character => {
            const entities = {
                "&": "&amp;",
                "<": "&lt;",
                ">": "&gt;",
                '"': "&quot;",
                "'": "&#039;"
            };

            return entities[character];
        });
    }

})();
