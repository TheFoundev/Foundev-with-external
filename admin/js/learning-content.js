
(() => {
    "use strict";

    /* =========================================================
       FOUNDEV — LEARNING CONTENT ADMIN
       File: admin/js/learning-content.js
       ========================================================= */

    const API = {
    status: "../backend/api/admin/learning-content.php?action=status",
    upload: "../backend/api/admin/learning-content-upload.php",
    index: "../backend/api/admin/learning-content-index.php",
    review: "../backend/api/admin/learning-content-review.php",
    approve: "../backend/api/admin/learning-content-approve.php",
    publish: "../backend/api/admin/learning-content-publish.php",
    delete: "../backend/api/admin/learning-content-delete.php"
};

    const $ = (selector, root = document) => root.querySelector(selector);
    const $$ = (selector, root = document) => [...root.querySelectorAll(selector)];

    const state = {
        projects: [],
        activeProject: null,
        review: null,
        section: "overview",
        loadingReview: false,
        uploading: false,
        approving: false,
        publishing: false
    };

    const el = {
        total: $("#lc-total-projects"),
        withContent: $("#lc-projects-with-content"),
        pending: $("#lc-pending-review"),
        published: $("#lc-published-projects"),

        search: $("#lc-project-search"),
        filter: $("#lc-content-filter"),
        list: $("#lc-project-list"),
        results: $("#lc-results-count"),
        empty: $("#lc-empty-state"),
        error: $("#lc-error-state"),
        errorMessage: $("#lc-error-message"),
        refresh: $("#lc-refresh-btn"),
        retry: $("#lc-retry-btn"),

        uploadModal: $("#lc-upload-modal"),
        uploadForm: $("#lc-upload-form"),
        uploadProjectName: $("#lc-upload-project-name"),
        uploadProjectId: $("#lc-upload-project-id"),
        uploadCatalogueId: $("#lc-upload-catalogue-id"),
        file: $("#lc-package-file"),
        fileName: $("#lc-selected-file-name"),
        uploadFeedback: $("#lc-upload-feedback"),
        uploadSubmit: $("#lc-upload-submit"),

        reviewModal: $("#lc-review-modal"),
        reviewProjectName: $("#lc-review-project-name"),
        reviewContent: $("#lc-review-content"),
        reviewModules: $("#lc-review-modules"),
        reviewLessons: $("#lc-review-lessons"),
        reviewAssessments: $("#lc-review-assessments"),
        reviewVersion: $("#lc-review-version"),
        reviewStatus: $("#lc-review-status"),
        approve: $("#lc-approve-btn"),
        publish: $("#lc-publish-btn"),

        toast: $("#admin-toast-container")
    };

    /* =========================================================
       GENERAL HELPERS
       ========================================================= */

    function esc(value) {
        return String(value ?? "").replace(/[&<>"']/g, character => ({
            "&": "&amp;",
            "<": "&lt;",
            ">": "&gt;",
            '"': "&quot;",
            "'": "&#39;"
        })[character]);
    }

    function object(value) {
        return value && typeof value === "object" && !Array.isArray(value)
            ? value
            : {};
    }

    function parse(value) {
        if (typeof value !== "string") return value;

        const trimmed = value.trim();

        if (!trimmed) return value;

        try {
            return JSON.parse(trimmed);
        } catch {
            return value;
        }
    }

    function first(...values) {
        return values.find(value =>
            value !== undefined &&
            value !== null &&
            value !== ""
        );
    }

    function asArray(value) {
        value = parse(value);

        if (Array.isArray(value)) return value;

        if (value && typeof value === "object") {
            for (const key of [
                "items",
                "data",
                "results",
                "modules",
                "lessons",
                "questions",
                "answers",
                "answer_keys",
                "assessments"
            ]) {
                if (Array.isArray(value[key])) return value[key];
            }
        }

        return [];
    }

    function display(value, fallback = "Not provided") {
        if (value === undefined || value === null || value === "") {
            return fallback;
        }

        if (typeof value === "string" || typeof value === "number") {
            return String(value);
        }

        return JSON.stringify(value, null, 2);
    }

    function setText(element, value) {
        if (element) element.textContent = String(value ?? "");
    }

    function show(element) {
        if (!element) return;
        element.hidden = false;
        element.removeAttribute("hidden");
    }

    function hide(element) {
        if (!element) return;
        element.hidden = true;
        element.setAttribute("hidden", "");
    }

    function toast(message, type = "info") {
        if (!el.toast) {
            console.log(`[Learning Content] ${message}`);
            return;
        }

        const item = document.createElement("div");
        item.className = `lc-toast lc-toast-${type}`;
        item.textContent = message;
        item.setAttribute("role", type === "error" ? "alert" : "status");

        el.toast.appendChild(item);

        window.setTimeout(() => item.remove(), 5000);
    }

    async function request(url, options = {}) {
        const response = await fetch(url, {
            credentials: "same-origin",
            cache: "no-store",
            ...options,
            headers: {
                Accept: "application/json",
                ...(options.headers || {})
            }
        });

        const raw = await response.text();
        let data;

        try {
            data = JSON.parse(raw);
        } catch {
            console.error("API returned non-JSON content:", raw.slice(0, 2000));
            throw new Error(
                `The server returned an invalid response (HTTP ${response.status}).`
            );
        }

        if (!response.ok || data.success === false) {
            throw new Error(
                first(data.message, data.error, `Request failed (HTTP ${response.status}).`)
            );
        }

        return data;
    }

    function postJSON(url, payload) {
        return request(url, {
            method: "POST",
            headers: { "Content-Type": "application/json" },
            body: JSON.stringify(payload)
        });
    }

    function makeCard(title, body) {
        return `
            <section class="lc-review-card">
                <div class="lc-review-card-header">
                    <h3>${esc(title)}</h3>
                </div>
                <div class="lc-review-card-body">${body}</div>
            </section>
        `;
    }

    function renderDetails(value) {
        value = object(value);
        const entries = Object.entries(value).filter(([, v]) => v !== undefined);

        if (!entries.length) {
            return '<p class="lc-muted">No additional details provided.</p>';
        }

        return `
            <dl class="lc-review-details">
                ${entries.map(([key, item]) => `
                    <dt>${esc(key.replaceAll("_", " "))}</dt>
                    <dd><pre>${esc(display(item))}</pre></dd>
                `).join("")}
            </dl>
        `;
    }

    function renderList(value) {
        const items = asArray(value);

        if (!items.length) {
            if (typeof value === "string" && value.trim()) {
                return `<p>${esc(value)}</p>`;
            }

            return '<p class="lc-muted">No items provided.</p>';
        }

        return `
            <ul>
                ${items.map(item => {
                    if (item && typeof item === "object") {
                        item = first(
                            item.title,
                            item.name,
                            item.label,
                            item.text,
                            item.description,
                            item.value,
                            JSON.stringify(item)
                        );
                    }

                    return `<li>${esc(item)}</li>`;
                }).join("")}
            </ul>
        `;
    }

    /*
     * A safe, deliberately small Markdown renderer.
     * HTML from uploaded files is escaped before formatting.
     */
    function renderMarkdown(value) {
        if (value === undefined || value === null || value === "") {
            return '<p class="lc-muted">No content provided.</p>';
        }

        let source = esc(display(value, ""));

        source = source.replace(
            /^### (.+)$/gm,
            "<h4>$1</h4>"
        );
        source = source.replace(
            /^## (.+)$/gm,
            "<h3>$1</h3>"
        );
        source = source.replace(
            /^# (.+)$/gm,
            "<h2>$1</h2>"
        );
        source = source.replace(
            /\*\*(.+?)\*\*/g,
            "<strong>$1</strong>"
        );
        source = source.replace(
            /(^|[^*])\*([^*\n]+)\*/g,
            "$1<em>$2</em>"
        );
        source = source.replace(
            /`([^`\n]+)`/g,
            "<code>$1</code>"
        );

        const blocks = source.split(/\n\s*\n/);

        return blocks.map(block => {
            block = block.trim();
            if (!block) return "";

            const lines = block.split(/\n/);

            if (lines.every(line => /^<h[234]>/.test(line))) {
                return block;
            }

            if (lines.every(line => /^[-*]\s+/.test(line))) {
                return `<ul>${lines.map(line =>
                    `<li>${line.replace(/^[-*]\s+/, "")}</li>`
                ).join("")}</ul>`;
            }

            if (lines.every(line => /^\d+\.\s+/.test(line))) {
                return `<ol>${lines.map(line =>
                    `<li>${line.replace(/^\d+\.\s+/, "")}</li>`
                ).join("")}</ol>`;
            }

            if (lines.every(line => /^&gt;/.test(line))) {
                return `<blockquote>${lines.map(line =>
                    line.replace(/^&gt;\s?/, "")
                ).join("<br>")}</blockquote>`;
            }

            return `<p>${lines.join("<br>")}</p>`;
        }).join("");
    }

    function closeModal(modal) {
        if (!modal) return;

        modal.hidden = true;
        modal.setAttribute("aria-hidden", "true");
    }

    function openModal(modal) {
        if (!modal) return;

        modal.hidden = false;
        modal.setAttribute("aria-hidden", "false");
    }

    /* =========================================================
       PROJECT LIST
       ========================================================= */

    function normalizeProject(value) {
        const project = object(value);
        const pkg = object(first(
            project.package,
            project.latest_package,
            {}
        ));

        const catalogueId = first(
            project.catalogue_id,
            project.catalogue_project_id,
            project.project_id,
            project.id
        );

        const packageId = first(
            project.package_id,
            project.latest_package_id,
            project.learning_content_package_id,
            pkg.id
        );

        const status = String(first(
            project.learning_content_status,
            project.content_status,
            project.package_status,
            pkg.status,
            project.status,
            "not_uploaded"
        )).toLowerCase();

        const hasContent =
            packageId !== undefined ||
            project.learning_content_available === true ||
            project.learning_content_available === 1 ||
            Boolean(project.package) ||
            Boolean(project.latest_package);

        return {
            ...project,
            catalogue_id: catalogueId ?? null,
            package_id: packageId ?? null,
            package: pkg,
            title: String(first(
                project.title,
                project.project_title,
                project.project_name,
                project.name,
                "Untitled project"
            )),
            description: String(first(
                project.description,
                project.short_description,
                ""
            )),
            content_status: hasContent ? status : "not_uploaded",
            has_content: hasContent
        };
    }

    async function loadProjects() {
        if (el.refresh) el.refresh.disabled = true;
        hide(el.error);

        try {
            const response = await request(API.status);

            const candidates = [
                response.projects,
                response.data?.projects,
                response.result?.projects,
                response.data,
                response.items
            ];

            const rows = candidates.find(Array.isArray) || [];
            state.projects = rows.map(normalizeProject);

            const withContent = state.projects.filter(p => p.has_content).length;

            const pending = state.projects.filter(p =>
                ["uploaded", "validated", "in_review", "awaiting_review"]
                    .includes(p.content_status)
            ).length;

            const published = state.projects.filter(
                p => p.content_status === "published"
            ).length;

            setText(el.total, first(
                response.summary?.total_projects,
                state.projects.length
            ));

            setText(el.withContent, first(
                response.summary?.projects_with_content,
                withContent
            ));

            setText(el.pending, first(
                response.summary?.pending_review,
                pending
            ));

            setText(el.published, first(
                response.summary?.published,
                published
            ));

            renderProjects();
        } catch (error) {
            console.error("Learning content project list failed:", error);
            setText(el.errorMessage, error.message);
            show(el.error);
            toast(error.message, "error");
        } finally {
            if (el.refresh) el.refresh.disabled = false;
        }
    }

    function renderProjects() {
        if (!el.list) return;

        const query = String(el.search?.value || "").trim().toLowerCase();
        const filter = String(el.filter?.value || "all");

        const projects = state.projects.filter(project => {
            const searchText = [
                project.title,
                project.description,
                project.catalogue_id
            ].join(" ").toLowerCase();

            if (query && !searchText.includes(query)) return false;

            if (filter === "missing" && project.has_content) return false;

            if (filter === "published" &&
                project.content_status !== "published") return false;

            if (filter === "draft" &&
                (!project.has_content || project.content_status === "published")) {
                return false;
            }

            return true;
        });

        el.list.replaceChildren();

        setText(el.results, `${projects.length} of ${state.projects.length} projects`);

        if (!projects.length) {
            show(el.empty);
            return;
        }

        hide(el.empty);
        hide(el.error);

        projects.forEach(project => {
            const row = document.createElement("article");
            row.className = "lc-project-row";

            const info = document.createElement("div");
            info.className = "lc-project-info";

            const heading = document.createElement("h3");
            heading.textContent = project.title;

            const description = document.createElement("p");
            description.textContent = project.description;

            const meta = document.createElement("p");
            meta.textContent = `Catalogue ID: ${project.catalogue_id ?? "Unavailable"}`;

            info.append(heading, description, meta);

            const actions = document.createElement("div");
            actions.className = "lc-project-actions";

            const status = document.createElement("span");
            status.className = "lc-project-status";
            status.textContent = project.has_content
                ? project.content_status.replaceAll("_", " ")
                : "Not uploaded";

            actions.appendChild(status);
if (project.has_content) {
    const reviewButton = document.createElement("button");
    reviewButton.type = "button";
    reviewButton.className = "admin-primary-button";
    reviewButton.textContent = "Review content";
    reviewButton.addEventListener("click", () => openReview(project));
    actions.appendChild(reviewButton);

    const deleteButton = document.createElement("button");
    deleteButton.type = "button";
    deleteButton.className = "admin-secondary-button lc-delete-button";
    deleteButton.textContent = "Delete content";
    deleteButton.addEventListener("click", () => {
        deleteLearningContent(project, deleteButton);
    });

    actions.appendChild(deleteButton);
}

            if (
                !project.has_content ||
                ["rejected", "validation_failed", "archived"].includes(project.content_status)
            ) {
                const uploadButton = document.createElement("button");
                uploadButton.type = "button";
                uploadButton.className = "admin-secondary-button";
                uploadButton.textContent = "Upload content";
                uploadButton.addEventListener("click", () => openUpload(project));
                actions.appendChild(uploadButton);
            }

            row.append(info, actions);
            el.list.appendChild(row);
        });
    }
/* =========================================================
   DELETE LEARNING CONTENT
   ========================================================= */

async function deleteLearningContent(project, button) {
    if (!project || project.catalogue_id == null) {
        toast("The project catalogue ID is missing.", "error");
        return;
    }

    if (button?.disabled) return;

    const confirmed = window.confirm(
        `Delete ALL learning content versions for "${project.title}"?\n\n` +
        "This permanently removes the uploaded ZIP packages and their database records.\n\n" +
        "The original catalogue project will NOT be deleted."
    );

    if (!confirmed) return;

    const originalText = button?.textContent || "Delete content";

    if (button) {
        button.disabled = true;
        button.textContent = "Deleting...";
    }

    try {
        const response = await postJSON(API.delete, {
            project_id: Number(project.catalogue_id)
        });

        // Close review if it is displaying this project.
        if (
            state.activeProject &&
            String(state.activeProject.catalogue_id) ===
            String(project.catalogue_id)
        ) {
            closeModal(el.reviewModal);
            state.review = null;
            state.activeProject = null;
        }

        toast(
            response.message || "Learning content deleted successfully.",
            "success"
        );

        await loadProjects();

    } catch (error) {
        console.error("Learning content deletion failed:", error);

        toast(error.message || "Unable to delete learning content.", "error");

    } finally {
        if (button) {
            button.disabled = false;
            button.textContent = originalText;
        }
    }
}
    /* =========================================================
       UPLOAD
       ========================================================= */

    function openUpload(project) {
        if (!el.uploadModal || !el.uploadForm) {
            toast("The upload modal could not be found in learning-content.html.", "error");
            return;
        }

        state.activeProject = project;
        el.uploadForm.reset();

        setText(el.uploadProjectName, project.title);
        setText(el.uploadProjectId, `Catalogue ID: ${project.catalogue_id}`);

        if (el.uploadCatalogueId) {
            el.uploadCatalogueId.value = String(project.catalogue_id);
        }

        setText(el.fileName, "No file selected");
        if (el.uploadFeedback) {
            el.uploadFeedback.textContent = "";
            hide(el.uploadFeedback);
        }

        openModal(el.uploadModal);
    }

    async function submitUpload(event) {
        event.preventDefault();

        if (state.uploading) return;

        const project = state.activeProject;
        const file = el.file?.files?.[0];

        if (!project || project.catalogue_id == null) {
            toast("Select a project before uploading.", "error");
            return;
        }

        if (!file || !/\.zip$/i.test(file.name)) {
            toast("Please select a valid ZIP file.", "error");
            return;
        }

        if (file.size > 50 * 1024 * 1024) {
            toast("The ZIP file must be 50 MB or smaller.", "error");
            return;
        }

        const form = new FormData();
        form.append("project_id", String(project.catalogue_id));
        form.append("content_package", file);

        state.uploading = true;

        if (el.uploadSubmit) {
            el.uploadSubmit.disabled = true;
            el.uploadSubmit.textContent = "Uploading...";
        }

        try {
            const response = await request(API.upload, {
                method: "POST",
                body: form
            });

            toast(response.message || "Package uploaded successfully.", "success");

            await loadProjects();

            const updated = state.projects.find(p =>
                String(p.catalogue_id) === String(project.catalogue_id)
            );

            closeModal(el.uploadModal);

            if (updated?.has_content) {
                await openReview(updated);
            }
        } catch (error) {
            console.error("Upload failed:", error);

            setText(el.uploadFeedback, error.message);
            show(el.uploadFeedback);
            toast(error.message, "error");
        } finally {
            state.uploading = false;

            if (el.uploadSubmit) {
                el.uploadSubmit.disabled = false;
                el.uploadSubmit.textContent = "Upload package";
            }
        }
    }

    /* =========================================================
       REVIEW API RESPONSE NORMALIZATION
       ========================================================= */

    function extractReview(response) {
        /*
         * The PHP API returns:
         * {
         *   success: true,
         *   message: "...",
         *   content: { modules, assessment_questions, ... }
         * }
         */
        let current = response;

        for (let i = 0; i < 8; i++) {
            if (!current || typeof current !== "object") break;

            if (
                Array.isArray(current.modules) ||
                Array.isArray(current.assessment_questions) ||
                current.manifest ||
                current.validation_report
            ) {
                return current;
            }

            const next = first(
                current.content,
                current.data?.content,
                current.data,
                current.result?.content,
                current.result
            );

            if (!next || next === current) break;
            current = next;
        }

        console.error("Could not find curriculum data in API response:", response);
        return object(current);
    }

    function reviewURL(project) {
        const url = new URL(API.review, window.location.href);

        url.searchParams.set("project_id", String(project.catalogue_id));

        const packageId = first(
            project.package_id,
            project.package?.id,
            project.latest_package_id
        );

        if (packageId != null) {
            url.searchParams.set("package_id", String(packageId));
        }

        return url.toString();
    }

    function normalizeReview(raw, project) {
        const data = object(raw);

        const manifest = object(parse(first(
            data.manifest,
            data.curriculum_manifest,
            data.package_manifest,
            {}
        )));

        const modules = asArray(data.modules);
        const standaloneAssessments = asArray(data.assessments);

        /*
         * The PHP endpoint puts lessons, questions and answer_key
         * inside each module. Flatten those arrays for the UI while
         * preserving the original module objects.
         */
        const allLessons = [];
        const allQuestions = [];
        const allAnswers = [];

        modules.forEach((module, moduleIndex) => {
            module = object(module);

            const moduleId = first(
                module.module_id,
                module.id,
                `module-${moduleIndex + 1}`
            );

            const moduleTitle = first(
                module.title,
                module.name,
                `Module ${moduleIndex + 1}`
            );

            asArray(module.lessons).forEach(lesson => {
                allLessons.push({
                    ...object(lesson),
                    module_id: first(lesson?.module_id, moduleId),
                    module_title: first(lesson?.module_title, moduleTitle)
                });
            });

            asArray(module.questions).forEach(question => {
                allQuestions.push({
                    ...object(question),
                    _module_id: first(question?._module_id, moduleId),
                    _module_title: first(question?._module_title, moduleTitle)
                });
            });

            const assessment = object(module.assessment);

            asArray(assessment.questions).forEach(question => {
                allQuestions.push({
                    ...object(question),
                    _module_id: first(question?._module_id, moduleId),
                    _module_title: first(question?._module_title, moduleTitle)
                });
            });

            /*
             * Important: answer keys are returned as module.answer_key.
             * They are not necessarily present in data.answer_keys.
             */
            const moduleAnswers = asArray(module.answer_key);

            moduleAnswers.forEach(answer => {
                allAnswers.push({
                    ...object(answer),
                    _module_id: first(answer?._module_id, moduleId),
                    _module_title: first(answer?._module_title, moduleTitle)
                });
            });
        });

        asArray(data.lessons).forEach(lesson => allLessons.push(object(lesson)));

        asArray(data.assessment_questions).forEach(question => {
            allQuestions.push(object(question));
        });

        asArray(data.questions).forEach(question => {
            allQuestions.push(object(question));
        });

        /*
         * Support an optional top-level answer array as well.
         */
        const topAnswers = first(
            data.answer_keys,
            data.answerKeys,
            data.answers,
            data.answer_key,
            data.correct_answers
        );

        if (topAnswers !== undefined) {
            const parsed = parse(topAnswers);

            if (Array.isArray(parsed)) {
                parsed.forEach(answer => allAnswers.push(object(answer)));
            } else if (parsed && typeof parsed === "object") {
                const nested = first(
                    parsed.answer_keys,
                    parsed.answers,
                    parsed.items,
                    parsed.results
                );

                if (Array.isArray(nested)) {
                    nested.forEach(answer => allAnswers.push(object(answer)));
                } else {
                    Object.entries(parsed).forEach(([questionId, value]) => {
                        if (value && typeof value === "object") {
                            allAnswers.push({
                                question_id: questionId,
                                ...value
                            });
                        } else {
                            allAnswers.push({
                                question_id: questionId,
                                correct_answer: value
                            });
                        }
                    });
                }
            }
        }

        /*
         * Remove duplicate questions by ID, retaining the richer copy.
         */
        const questionMap = new Map();

        allQuestions.forEach(question => {
            question = object(question);

            const id = first(
                question.question_id,
                question.id,
                question.uuid
            );

            const key = id != null
                ? String(id)
                : `${question._module_id || ""}:${first(
                    question.question_text,
                    question.question,
                    question.prompt,
                    question.text,
                    JSON.stringify(question)
                )}`;

            if (!questionMap.has(key)) {
                questionMap.set(key, question);
            } else {
                const existing = questionMap.get(key);
                questionMap.set(key, { ...existing, ...question });
            }
        });

        const questions = [...questionMap.values()];

        /*
         * Index answers by question ID, then attach them to questions.
         */
        const answerMap = new Map();

        allAnswers.forEach(answer => {
            answer = object(answer);

            const questionId = first(
                answer.question_id,
                answer.questionId,
                answer.id
            );

            if (questionId != null) {
                answerMap.set(String(questionId), answer);
            }
        });

        questions.forEach(question => {
            const questionId = first(
                question.question_id,
                question.id,
                question.uuid
            );

            const matchingAnswer = questionId != null
                ? answerMap.get(String(questionId))
                : null;

            if (matchingAnswer) {
                question.answer_key = {
                    ...object(question.answer_key),
                    ...matchingAnswer
                };
            }
        });

        /*
         * Include standalone assessments' nested questions.
         */
        standaloneAssessments.forEach(assessment => {
            asArray(first(
                assessment?.questions,
                assessment?.assessment_questions,
                assessment?.question_bank,
                assessment?.items,
                []
            )).forEach(question => {
                const candidate = {
                    ...object(question),
                    assessment_title: first(
                        question?.assessment_title,
                        assessment?.title,
                        assessment?.name
                    )
                };

                const id = first(candidate.question_id, candidate.id, candidate.uuid);
                const key = id != null
                    ? String(id)
                    : JSON.stringify(candidate);

                if (!questionMap.has(key)) {
                    questionMap.set(key, candidate);
                }
            });
        });

        const validation = object(parse(first(
            data.validation_report,
            data.validation_report_json,
            data.validation,
            {}
        )));

        const documentation = object(parse(first(
            data.documentation,
            data.docs,
            {}
        )));

        const packageInfo = object(first(
            data.package,
            data.package_info,
            {}
        ));

        const status = String(first(
            data.status,
            data.publication_status,
            packageInfo.status,
            project.content_status,
            "uploaded"
        )).toLowerCase();

        const validationPassed =
            validation.validation_passed === true ||
            validation.validation_passed === 1 ||
            data.validation_passed === true ||
            data.validation_passed === 1;

        return {
            raw: data,
            project,
            package: {
                ...packageInfo,
                id: first(data.package_id, packageInfo.id, project.package_id),
                version_number: first(
                    data.version_number,
                    data.package_version,
                    packageInfo.version_number
                )
            },
            manifest,
            modules,
            lessons: allLessons,
            assessments: standaloneAssessments,
            questions: [...questionMap.values()],
            answers: allAnswers,
            validation,
            documentation,
            status,
            validationPassed,

            readme: first(
                data.readme_content,
                data.readme,
                documentation["README.md"],
                documentation.readme,
                ""
            ),
            overview: first(
                data.overview,
                documentation.overview,
                ""
            ),
            summary: first(
                data.project_summary,
                documentation.project_summary,
                documentation["PROJECT_SUMMARY.md"],
                ""
            ),
            setup: first(
                data.setup_guide,
                documentation.setup_guide,
                documentation["setup-guide.md"],
                ""
            ),
            prerequisites: first(
                data.prerequisites,
                documentation.prerequisites,
                documentation["prerequisites.md"],
                ""
            ),
            architecture: first(
                data.architecture,
                documentation.architecture,
                documentation["architecture.md"],
                ""
            ),
            glossary: first(
                data.glossary,
                documentation.glossary,
                documentation["glossary.md"],
                ""
            ),
            references: asArray(first(
                data.references,
                documentation.references,
                []
            )),
            rubric: object(first(
                data.evaluation_rubric,
                documentation.evaluation_rubric,
                {}
            ))
        };
    }

    /* =========================================================
       LOAD REVIEW
       ========================================================= */

    async function openReview(project) {
        if (state.loadingReview) return;

        if (!project || project.catalogue_id == null) {
            toast("The project catalogue ID is missing.", "error");
            return;
        }

        state.activeProject = project;
        state.loadingReview = true;

        setText(el.reviewProjectName, project.title);

        if (el.reviewContent) {
            el.reviewContent.innerHTML = `
                <div class="lc-state">
                    <strong>Loading learning content...</strong>
                    <p>Retrieving modules, lessons, assessments and answer keys.</p>
                </div>
            `;
        }

        openModal(el.reviewModal);

        try {
            if (project.package_id) {
                const indexed = await postJSON(API.index, {
                    package_id: Number(project.package_id)
                });
                if (Array.isArray(indexed.summary?.warnings) && indexed.summary.warnings.length) {
                    const details = indexed.summary.warnings
                        .map(warning => `${warning.path}: ${warning.reason}`)
                        .join(" | ");
                    toast(`Package index warnings: ${details}`, "info");
                }
            }
            const response = await request(reviewURL(project));
            const raw = extractReview(response);

            state.review = normalizeReview(raw, project);
            state.section = "overview";

            console.info("Learning content loaded:", {
                projectId: project.catalogue_id,
                packageId: state.review.package.id,
                modules: state.review.modules.length,
                lessons: state.review.lessons.length,
                questions: state.review.questions.length,
                answers: state.review.answers.length,
                validationPassed: state.review.validationPassed
            });

            renderNavigation();
            renderSection("overview");
        } catch (error) {
            console.error("Review loading failed:", error);

            if (el.reviewContent) {
                el.reviewContent.innerHTML = `
                    <div class="lc-state lc-state-error">
                        <strong>Unable to load learning content</strong>
                        <p>${esc(error.message)}</p>
                        <button type="button" data-lc-retry-review>Try again</button>
                    </div>
                `;

                $("[data-lc-retry-review]", el.reviewContent)
                    ?.addEventListener("click", () => openReview(project));
            }

            toast(error.message, "error");
        } finally {
            state.loadingReview = false;
        }
    }

    async function reloadReview() {
        if (!state.activeProject) return;

        const response = await request(reviewURL(state.activeProject));
        state.review = normalizeReview(
            extractReview(response),
            state.activeProject
        );

        renderNavigation();
        renderSection(state.section);
    }

    /* =========================================================
       CURRICULUM ACCESSORS
       ========================================================= */

    function allLessons(data) {
        const lessons = [...data.lessons];

        data.modules.forEach(module => {
            asArray(module.lessons).forEach(lesson => {
                const id = first(lesson?.lesson_id, lesson?.id, lesson?.title);

                const exists = lessons.some(existing =>
                    String(first(existing.lesson_id, existing.id, existing.title)) === String(id)
                );

                if (!exists) {
                    lessons.push({
                        ...object(lesson),
                        module_title: first(lesson?.module_title, module.title)
                    });
                }
            });
        });

        return lessons;
    }

    function questionText(question) {
        return display(first(
            question.question_text,
            question.question,
            question.prompt,
            question.text,
            question.title
        ), "Question text not provided.");
    }

    function optionsFor(question) {
        return asArray(first(
            question.options,
            question.choices,
            question.answers,
            question.option_list,
            []
        ));
    }

    function answerForQuestion(question, data) {
        const embedded = question.answer_key;

        if (embedded && typeof embedded === "object") {
            const answer = first(
                embedded.correct_answer,
                embedded.correctAnswer,
                embedded.correct_option,
                embedded.correct_option_id,
                embedded.expected_answer,
                embedded.answer,
                embedded.solution
            );

            if (answer !== undefined) return answer;
        }

        const direct = first(
            question.correct_answer,
            question.correctAnswer,
            question.correct_option,
            question.correct_option_id,
            question.expected_answer,
            question.solution
        );

        if (direct !== undefined) return direct;

        const id = first(question.question_id, question.id, question.uuid);

        const match = data.answers.find(answer =>
            String(first(answer.question_id, answer.questionId, answer.id)) === String(id)
        );

        if (!match) return undefined;

        return first(
            match.correct_answer,
            match.correctAnswer,
            match.correct_option,
            match.correct_option_id,
            match.expected_answer,
            match.answer,
            match.solution
        );
    }

    function answerExplanation(question, data) {
        const embedded = object(question.answer_key);

        if (first(
            embedded.explanation_correct,
            embedded.explanation,
            embedded.rationale,
            embedded.explanation_wrong
        ) !== undefined) {
            return first(
                embedded.explanation_correct,
                embedded.explanation,
                embedded.rationale,
                embedded.explanation_wrong
            );
        }

        const id = first(question.question_id, question.id, question.uuid);

        const match = data.answers.find(answer =>
            String(first(answer.question_id, answer.questionId, answer.id)) === String(id)
        );

        return first(
            question.explanation,
            match?.explanation_correct,
            match?.explanation,
            match?.rationale,
            ""
        );
    }

    /* =========================================================
       OVERVIEW
       ========================================================= */

    function renderOverview(data) {
        const manifest = data.manifest;

        const outcomes = first(
            manifest.learning_outcomes,
            data.raw.learning_outcomes,
            data.raw.learning_objectives,
            []
        );

        const overviewText = first(
            data.overview,
            data.summary,
            data.readme,
            data.raw.description,
            ""
        );

        return `
            <div class="lc-review-overview">
                <div class="lc-review-stats">
                    <div class="lc-review-stat">
                        <span>Modules</span>
                        <strong>${data.modules.length}</strong>
                    </div>
                    <div class="lc-review-stat">
                        <span>Lessons</span>
                        <strong>${allLessons(data).length}</strong>
                    </div>
                    <div class="lc-review-stat">
                        <span>Questions</span>
                        <strong>${data.questions.length}</strong>
                    </div>
                    <div class="lc-review-stat">
                        <span>Version</span>
                        <strong>${esc(first(
                            data.package.version_number,
                            manifest.package_version,
                            manifest.version,
                            "Unknown"
                        ))}</strong>
                    </div>
                </div>

                ${makeCard("Project overview", renderMarkdown(overviewText))}

                ${makeCard("Project details", renderDetails({
                    project_title: first(data.raw.project_title, data.project.title),
                    description: data.raw.description,
                    project_slug: manifest.project_slug,
                    package_version: manifest.package_version,
                    content_schema_version: manifest.content_schema_version,
                    generation_timestamp: manifest.generation_timestamp,
                    original_filename: data.raw.original_filename,
                    package_id: data.package.id,
                    status: data.status
                }))}

                ${makeCard("Learning outcomes", renderList(outcomes))}

                ${makeCard("Manifest", renderDetails({
                    declared_modules: manifest.module_count,
                    declared_lessons: manifest.lesson_count,
                    declared_assessment_questions: manifest.assessment_question_count,
                    included_files: Array.isArray(manifest.included_files)
                        ? `${manifest.included_files.length} files`
                        : "Not provided"
                }))}

                ${makeCard("Validation", `
                    <p><strong>${data.validationPassed
                        ? "Validation passed"
                        : "Validation has not been confirmed"}</strong></p>
                    <p>Modules: ${esc(data.validation.module_count ?? data.modules.length)}</p>
                    <p>Lessons: ${esc(data.validation.lesson_count ?? allLessons(data).length)}</p>
                    <p>Assessment questions: ${esc(
                        data.validation.assessment_question_count ?? data.questions.length
                    )}</p>
                    <p>Answer keys: ${esc(
                        data.validation.answer_key_count ?? data.answers.length
                    )}</p>
                `)}
            </div>
        `;
    }

    /* =========================================================
       MODULES AND LESSONS
       ========================================================= */

    function renderModules(data) {
        if (!data.modules.length) {
            return '<p class="lc-muted">No modules were returned by the API.</p>';
        }

        return data.modules.map((module, index) => {
            const lessons = asArray(module.lessons);
            const questions = asArray(module.questions);
            const answers = asArray(module.answer_key);

            return makeCard(
                `${index + 1}. ${first(module.title, module.module_title, "Untitled module")}`,
                `
                    <p>${esc(first(module.description, "No module description provided."))}</p>

                    ${renderDetails({
                        module_id: module.module_id,
                        estimated_duration: module.estimated_duration,
                        lesson_count: lessons.length,
                        assessment_question_count: questions.length,
                        answer_key_count: answers.length
                    })}

                    ${makeCard("Learning objectives", renderList(module.learning_objectives))}
                    ${makeCard("Prerequisites", renderList(module.prerequisites))}
                    ${makeCard("Concepts covered", renderList(module.concepts_covered))}
                    ${makeCard("Practical outcomes", renderList(module.practical_outcomes))}
                    ${makeCard("Completion criteria", renderList(module.completion_criteria))}

                    <h4>Lessons (${lessons.length})</h4>

                    ${lessons.length ? lessons.map((lesson, lessonIndex) => `
                        <article class="lc-question-preview">
                            <h4>${lessonIndex + 1}. ${esc(first(
                                lesson.title,
                                lesson.lesson_id,
                                "Untitled lesson"
                            ))}</h4>
                            <p class="lc-muted">${esc(first(lesson.lesson_id, ""))}</p>
                            ${renderMarkdown(first(lesson.content, lesson.description, ""))}
                        </article>
                    `).join("") : '<p class="lc-muted">No lessons found in this module.</p>'}

                    <h4>Exercises (${asArray(module.exercises).length})</h4>

                    ${asArray(module.exercises).map(exercise => `
                        <article class="lc-question-preview">
                            <p class="lc-muted">${esc(exercise.file_path || "")}</p>
                            ${renderMarkdown(exercise.content || exercise.description || "")}
                        </article>
                    `).join("")}
                `
            );
        }).join("");
    }

    function renderLessons(data) {
        const lessons = allLessons(data);

        if (!lessons.length) {
            return '<p class="lc-muted">No lesson content was returned by the API.</p>';
        }

        return lessons.map((lesson, index) => makeCard(
            `${index + 1}. ${first(lesson.title, lesson.lesson_id, "Untitled lesson")}`,
            `
                <p class="lc-muted">
                    Module: ${esc(first(lesson.module_title, lesson.module_id, "Not specified"))}
                </p>
                ${renderDetails({
                    lesson_id: lesson.lesson_id,
                    duration: lesson.duration,
                    estimated_duration: lesson.estimated_duration,
                    content_format: lesson.content_format,
                    file_path: lesson.file_path
                })}
                ${renderMarkdown(first(
                    lesson.content,
                    lesson.body,
                    lesson.markdown,
                    lesson.description,
                    ""
                ))}
            `
        )).join("");
    }

    /* =========================================================
       ASSESSMENTS
       ========================================================= */

    function renderQuestion(question, index, data) {
        question = object(question);

        const options = optionsFor(question);
        const answer = answerForQuestion(question, data);
        const explanation = answerExplanation(question, data);

        const optionHTML = options.length
            ? `<ol class="lc-question-options" type="A">
                ${options.map(option => {
                    const label = option && typeof option === "object"
                        ? first(
                            option.text,
                            option.label,
                            option.option_text,
                            option.value,
                            JSON.stringify(option)
                        )
                        : option;

                    const correct = answer !== undefined &&
                        String(first(
                            option?.option_id,
                            option?.id,
                            option?.key,
                            option?.label
                        )) === String(answer);

                    return `<li>${esc(label)}${correct ? " — Correct answer" : ""}</li>`;
                }).join("")}
            </ol>`
            : '<p class="lc-muted">No answer options supplied.</p>';

        return `
            <article class="lc-question-preview">
                <h4>Question ${index + 1}: ${esc(first(
                    question.question_id,
                    question.id,
                    ""
                ))}</h4>

                <p class="lc-muted">
                    ${esc(first(
                        question._module_title,
                        question.module_title,
                        question.assessment_title,
                        ""
                    ))}
                </p>

                <div class="lc-markdown-content">
                    ${renderMarkdown(questionText(question))}
                </div>

                ${optionHTML}

                ${answer !== undefined
                    ? `<p><strong>Correct answer:</strong> ${esc(display(answer))}</p>`
                    : '<p class="lc-muted">No answer was matched to this question.</p>'}

                ${explanation
                    ? `<details><summary>Explanation</summary>${renderMarkdown(explanation)}</details>`
                    : ""}
            </article>
        `;
    }

    function renderAssessments(data) {
        let html = "";

        data.assessments.forEach((assessment, index) => {
            const questions = asArray(first(
                assessment.questions,
                assessment.assessment_questions,
                assessment.question_bank,
                assessment.items,
                []
            ));

            html += makeCard(
                first(assessment.title, assessment.name, `Assessment ${index + 1}`),
                `
                    ${renderMarkdown(first(
                        assessment.description,
                        assessment.instructions,
                        assessment.summary,
                        ""
                    ))}

                    ${renderDetails({
                        assessment_id: assessment.assessment_id ?? assessment.id,
                        type: assessment.type,
                        passing_score: assessment.passing_score,
                        duration: assessment.duration,
                        question_count: questions.length
                    })}

                    ${questions.map((question, questionIndex) =>
                        renderQuestion(question, questionIndex, data)
                    ).join("")}
                `
            );
        });

        if (data.questions.length) {
            html += makeCard(
                `Assessment question bank (${data.questions.length})`,
                data.questions.map((question, index) =>
                    renderQuestion(question, index, data)
                ).join("")
            );
        }

        return html || '<p class="lc-muted">No assessments or questions were returned.</p>';
    }

    /* =========================================================
       ANSWER KEYS
       ========================================================= */

    function renderAnswers(data) {
        /*
         * Use the answer records read from each module's answer_key.
         * Also show embedded answer_key data attached to questions.
         */
        const answerRecords = [...data.answers];

        data.questions.forEach(question => {
            const embedded = question.answer_key;

            if (embedded && typeof embedded === "object") {
                const id = first(
                    embedded.question_id,
                    question.question_id,
                    question.id
                );

                const exists = answerRecords.some(answer =>
                    String(first(answer.question_id, answer.questionId, answer.id)) === String(id)
                );

                if (!exists) {
                    answerRecords.push({
                        ...embedded,
                        question_id: id,
                        question_text: questionText(question),
                        _module_title: first(
                            question._module_title,
                            question.module_title,
                            ""
                        )
                    });
                }
            }
        });

        if (!answerRecords.length) {
            return `
                <p class="lc-muted">
                    No structured answer records were found in the API response.
                    Check the browser console and the PHP review endpoint.
                </p>
            `;
        }

        return `
            <p>Answer records returned: <strong>${answerRecords.length}</strong></p>

            ${answerRecords.map((answer, index) => {
                answer = object(answer);

                const correctAnswer = first(
                    answer.correct_answer,
                    answer.correctAnswer,
                    answer.correct_option,
                    answer.correct_option_id,
                    answer.expected_answer,
                    answer.answer,
                    answer.solution,
                    answer.value
                );

                const explanation = first(
                    answer.explanation_correct,
                    answer.explanation,
                    answer.rationale,
                    ""
                );

                return makeCard(
                    `Answer ${index + 1}: ${first(
                        answer.question_id,
                        answer.title,
                        answer.question_text,
                        "Answer record"
                    )}`,
                    `
                        <p class="lc-muted">
                            ${esc(first(answer._module_title, answer.module_title, ""))}
                        </p>

                        ${answer.question_text
                            ? `<p><strong>Question:</strong> ${esc(answer.question_text)}</p>`
                            : ""}

                        <p><strong>Correct answer:</strong> ${
                            correctAnswer !== undefined
                                ? esc(display(correctAnswer))
                                : "Not specified in this record"
                        }</p>

                        ${explanation
                            ? `<h4>Explanation</h4>${renderMarkdown(explanation)}`
                            : ""}

                        ${answer.explanation_wrong !== undefined
                            ? `<h4>Incorrect answer explanations</h4>${renderDetails({
                                explanation_wrong: answer.explanation_wrong
                            })}`
                            : ""}

                        ${makeCard("Full answer record", renderDetails(answer))}
                    `
                );
            }).join("")}
        `;
    }

    /* =========================================================
       DOCUMENTATION
       ========================================================= */

    function renderDocumentation(data) {
        const docs = data.documentation;

        const sections = [
            ["README", first(data.readme, docs["README.md"], docs.readme)],
            ["Project overview", first(data.overview, docs.overview)],
            ["Project summary", first(data.summary, docs["PROJECT_SUMMARY.md"])],
            ["Setup guide", first(data.setup, docs["setup-guide.md"])],
            ["Prerequisites", first(data.prerequisites, docs["prerequisites.md"])],
            ["Architecture", first(data.architecture, docs["architecture.md"])],
            ["Glossary", first(data.glossary, docs["glossary.md"])],
            ["All assessment answers", docs["ALL_ASSESSMENT_ANSWERS.md"]],
            ["Final project requirements", docs["final-project/requirements.md"]],
            ["Final project solution guide", docs["final-project/solution-guide.md"]]
        ];

        let html = sections
            .filter(([, value]) =>
                value !== undefined && value !== null && value !== ""
            )
            .map(([title, value]) => makeCard(title, renderMarkdown(value)))
            .join("");

        if (data.references.length) {
            html += makeCard("References", renderList(data.references));
        }

        if (Object.keys(data.rubric).length) {
            html += makeCard("Evaluation rubric", renderDetails(data.rubric));
        }

        if (data.raw.project_json) {
            html += makeCard("Project metadata", renderDetails(data.raw.project_json));
        }

        const files = asArray(data.raw.project_files);

        if (files.length) {
            html += makeCard("Files in package", renderList(files));
        }

        return html || '<p class="lc-muted">No documentation fields were returned.</p>';
    }

    /* =========================================================
       VALIDATION
       ========================================================= */

    function renderValidation(data) {
        const report = data.validation;

        return `
            ${makeCard("Validation status", `
                <p><strong>${data.validationPassed
                    ? "Validation passed"
                    : "Validation has not been confirmed"}</strong></p>
                <p>${esc(first(report.validated_at, "Timestamp unavailable"))}</p>
            `)}

            ${makeCard("Validation counts", renderDetails({
                module_count: report.module_count,
                lesson_count: report.lesson_count,
                assessment_count: report.assessment_count,
                assessment_question_count: report.assessment_question_count,
                answer_key_count: report.answer_key_count,
                declared_counts: report.declared_counts,
                actual_counts: report.actual_counts
            }))}

            ${makeCard("Validation errors", renderList(report.errors))}

            ${makeCard("Validation warnings", renderList(report.warnings))}

            ${makeCard("Full validation report", renderDetails(report))}
        `;
    }

    /* =========================================================
       REVIEW NAVIGATION
       ========================================================= */

    const SECTIONS = [
        ["overview", "Project overview"],
        ["modules", "Modules & lessons"],
        ["lessons", "Lessons"],
        ["assessments", "Assessments"],
        ["answers", "Answer keys"],
        ["documentation", "Documentation"],
        ["validation", "Validation"]
    ];

    function sectionFromLabel(label) {
        label = String(label || "").trim().toLowerCase();

        if (label.includes("overview")) return "overview";
        if (label.includes("module")) return "modules";
        if (label.includes("lesson")) return "lessons";
        if (label.includes("assessment") || label.includes("question")) return "assessments";
        if (label.includes("answer")) return "answers";
        if (label.includes("documentation") || label.includes("readme")) return "documentation";
        if (label.includes("validation")) return "validation";

        return null;
    }

    function renderNavigation() {
        if (!el.reviewModal) return;

        const nav = $("[data-lc-review-nav]", el.reviewModal);

        /*
         * If the HTML provides a dedicated navigation container,
         * populate it. Otherwise bind the existing HTML navigation.
         */
        if (nav) {
            nav.innerHTML = SECTIONS.map(([id, label]) => `
                <button
                    type="button"
                    data-review-section="${id}"
                    class="lc-review-nav-item ${state.section === id ? "is-active" : ""}">
                    ${esc(label)}
                </button>
            `).join("");

            $$("[data-review-section]", nav).forEach(button => {
                button.addEventListener("click", () => {
                    renderSection(button.dataset.reviewSection);
                });
            });

            return;
        }

        $$("button, a, [role='tab'], [data-review-section]", el.reviewModal)
            .forEach(button => {
                const section = button.dataset.reviewSection ||
                    sectionFromLabel(button.textContent);

                if (!section || button.dataset.lcBound === "true") return;

                button.dataset.lcBound = "true";

                button.addEventListener("click", event => {
                    event.preventDefault();
                    renderSection(section);
                });
            });
    }

    function updateActiveNavigation() {
        if (!el.reviewModal) return;

        $$("[data-review-section], button, a, [role='tab']", el.reviewModal)
            .forEach(button => {
                const section = button.dataset.reviewSection ||
                    sectionFromLabel(button.textContent);

                if (!section) return;

                button.classList.toggle("is-active", section === state.section);

                if (button.getAttribute("role") === "tab") {
                    button.setAttribute(
                        "aria-selected",
                        String(section === state.section)
                    );
                }
            });
    }

    function renderSection(section) {
        const data = state.review;

        if (!data || !el.reviewContent) return;

        const renderers = {
            overview: renderOverview,
            modules: renderModules,
            lessons: renderLessons,
            assessments: renderAssessments,
            answers: renderAnswers,
            documentation: renderDocumentation,
            validation: renderValidation
        };

        if (!renderers[section]) section = "overview";

        state.section = section;

        try {
            el.reviewContent.innerHTML = renderers[section](data);
        } catch (error) {
            console.error(`Could not render "${section}":`, error, data);

            el.reviewContent.innerHTML = `
                <div class="lc-state lc-state-error">
                    <strong>Unable to render this section</strong>
                    <p>${esc(error.message)}</p>
                    <p>Open the browser console for details.</p>
                </div>
            `;
        }

        setText(el.reviewProjectName, data.project.title);
        setText(el.reviewModules, data.modules.length);
        setText(el.reviewLessons, allLessons(data).length);
        setText(el.reviewAssessments, data.questions.length);

        setText(el.reviewVersion, `Version ${first(
            data.package.version_number,
            data.manifest.package_version,
            data.manifest.version,
            "Unknown"
        )}`);

        setText(el.reviewStatus, data.status);

        updateActiveNavigation();
        updateActions();
    }

    /* =========================================================
       APPROVE AND PUBLISH
       ========================================================= */

    function actionPayload() {
        const data = state.review;

        if (!data) throw new Error("No learning-content package is open.");

        const projectId = first(
            data.raw.project_id,
            data.project.catalogue_id
        );

        const packageId = first(
            data.raw.package_id,
            data.package.id,
            state.activeProject?.package_id
        );

        if (projectId == null || packageId == null) {
            throw new Error("The API response is missing project_id or package_id.");
        }

        return {
            project_id: Number(projectId),
            package_id: Number(packageId)
        };
    }

    function updateActions() {
        const data = state.review;
        if (!data) return;

        const status = String(data.status || "").toLowerCase();
        const valid = data.validationPassed;

        if (el.approve) {
            el.approve.disabled =
                !valid ||
                ["approved", "published", "archived"].includes(status) ||
                state.approving ||
                state.publishing;
        }

        if (el.publish) {
            el.publish.disabled =
                !valid ||
                status !== "approved" ||
                state.approving ||
                state.publishing;
        }
    }

    async function approveContent() {
        if (state.approving || state.publishing) return;

        if (!state.review?.validationPassed) {
            toast("Backend validation must pass before approval.", "error");
            return;
        }

        if (!window.confirm("Approve this learning-content package?")) return;

        state.approving = true;
        updateActions();

        try {
            const response = await postJSON(API.approve, actionPayload());

            toast(response.message || "Content approved.", "success");

            await reloadReview();
            await loadProjects();
        } catch (error) {
            console.error("Approval failed:", error);
            toast(error.message, "error");
        } finally {
            state.approving = false;
            updateActions();
        }
    }

    async function publishContent() {
        if (state.approving || state.publishing) return;

        if (
            !state.review?.validationPassed ||
            String(state.review.status).toLowerCase() !== "approved"
        ) {
            toast("The package must pass validation and be approved first.", "error");
            return;
        }

        if (!window.confirm("Publish this learning-content package to students?")) {
            return;
        }

        state.publishing = true;
        updateActions();

        try {
            const response = await postJSON(API.publish, actionPayload());

            toast(response.message || "Content published.", "success");

            await reloadReview();
            await loadProjects();
        } catch (error) {
            console.error("Publishing failed:", error);
            toast(error.message, "error");
        } finally {
            state.publishing = false;
            updateActions();
        }
    }

    /* =========================================================
       INITIALIZATION AND EVENT HANDLERS
       ========================================================= */

    function init() {
        el.search?.addEventListener("input", renderProjects);
        el.filter?.addEventListener("change", renderProjects);
        el.refresh?.addEventListener("click", loadProjects);
        el.retry?.addEventListener("click", loadProjects);
        el.uploadForm?.addEventListener("submit", submitUpload);

        el.file?.addEventListener("change", () => {
            const file = el.file.files?.[0];

            setText(
                el.fileName,
                file
                    ? `${file.name} (${Math.round(file.size / 1024)} KB)`
                    : "No file selected"
            );
        });

        el.approve?.addEventListener("click", approveContent);
        el.publish?.addEventListener("click", publishContent);

        $$("[data-close-modal]").forEach(button => {
            button.addEventListener("click", () => {
                const modal = document.getElementById(button.dataset.closeModal);
                closeModal(modal);
            });
        });

        $$(".admin-modal-backdrop").forEach(modal => {
            modal.addEventListener("click", event => {
                if (event.target === modal) closeModal(modal);
            });
        });

        document.addEventListener("keydown", event => {
            if (event.key === "Escape") {
                const modal = $(".admin-modal-backdrop:not([hidden])");
                if (modal) closeModal(modal);
            }
        });

        loadProjects();
    }

    if (document.readyState === "loading") {
        document.addEventListener("DOMContentLoaded", init, { once: true });
    } else {
        init();
    }
})();
