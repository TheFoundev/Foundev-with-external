"use strict";

(() => {
    const API = "../backend/api/admin/learning-assessments.php";
    const $ = (selector, root = document) => root.querySelector(selector);
    const esc = value => String(value ?? "").replace(/[&<>"']/g, char => ({ "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#39;" })[char]);
    const state = { rows: [], selected: null, attempts: [] };
    const form = $("#assessment-settings-form");
    const message = $("#assessment-admin-message");

    function inform(text, error = false) {
        message.textContent = text;
        message.hidden = !text;
        message.classList.toggle("is-error", error);
    }
    function toast(text, error = false) {
        const node = document.createElement("div");
        node.className = `assessment-admin-toast${error ? " is-error" : ""}`;
        node.textContent = text;
        $("#admin-toast-container").append(node);
        setTimeout(() => node.remove(), 4500);
    }
    async function request(url, options = {}) {
        const response = await fetch(url, { credentials: "same-origin", cache: "no-store", ...options, headers: { Accept: "application/json", ...(options.body ? { "Content-Type": "application/json" } : {}), ...(options.headers || {}) } });
        const data = await response.json().catch(() => ({}));
        if (!response.ok || !data.success) throw new Error(data.message || `Request failed (${response.status}).`);
        return data;
    }
    function api(action, params = {}) {
        const url = new URL(API, location.href);
        url.searchParams.set("action", action);
        Object.entries(params).forEach(([key, value]) => url.searchParams.set(key, value));
        return url.href;
    }
    function rowKey(row) { return `${row.project_id}::${row.stable_key}`; }
    function localDateTime(value) {
        if (!value) return "";
        const date = new Date(`${String(value).replace(" ", "T")}Z`);
        if (Number.isNaN(date.getTime())) return "";
        const pad = number => String(number).padStart(2, "0");
        return `${date.getFullYear()}-${pad(date.getMonth() + 1)}-${pad(date.getDate())}T${pad(date.getHours())}:${pad(date.getMinutes())}`;
    }
    function utcDateTime(value) {
        if (!value) return null;
        const date = new Date(value);
        return Number.isNaN(date.getTime()) ? null : date.toISOString().slice(0, 19).replace("T", " ");
    }
    function fillSettings(row) {
        form.elements.status.value = row.status || "draft";
        form.elements.duration_minutes.value = row.duration_minutes || "";
        form.elements.available_from.value = localDateTime(row.available_from);
        form.elements.deadline_at.value = localDateTime(row.deadline_at);
        form.elements.max_attempts.value = row.max_attempts || 3;
        form.elements.max_violations.value = row.max_violations || 3;
        form.elements.show_score_on_submit.checked = Boolean(row.show_score_on_submit);
        form.elements.log_resume_as_violation.checked = Boolean(row.log_resume_as_violation);
    }
    async function loadAssessments(selectedKey = null) {
        inform("Loading package assessments…");
        const data = await request(api("list"));
        state.rows = data.assessments || [];
        const select = $("#assessment-select");
        select.innerHTML = '<option value="">Choose an assessment</option>' + state.rows.map(row => `<option value="${esc(rowKey(row))}">${esc(row.project_title)} · ${esc(row.module_title || "Package assessment")} · ${esc(row.display_title)}</option>`).join("");
        if (!state.rows.length) {
            state.selected = null;
            select.innerHTML = '<option value="">No published assessments</option>';
            fillSettings({});
            $("#assessment-select-meta").textContent = "Publish a learning package containing assessments to configure them here.";
            $("#attempt-list").innerHTML = '<p class="assessment-muted">No attempts to show.</p>';
            inform(""); return;
        }
        const desired = state.rows.find(row => rowKey(row) === selectedKey) || state.rows[0];
        select.value = rowKey(desired);
        await selectAssessment(desired);
        inform("");
    }
    async function selectAssessment(row) {
        state.selected = row;
        fillSettings(row);
        $("#assessment-select-meta").textContent = `${row.question_count} questions · ${row.attempts_count} attempts · ${row.review_count} awaiting review`;
        await loadAttempts();
    }
    async function loadAttempts() {
        if (!state.selected?.setting_id) {
            state.attempts = [];
            $("#attempt-count").textContent = "No settings yet";
            $("#attempt-list").innerHTML = '<p class="assessment-muted">Save the assessment settings before student attempts can be recorded.</p>';
            return;
        }
        const data = await request(api("attempts", { setting_id: state.selected.setting_id }));
        state.attempts = data.attempts || [];
        $("#attempt-count").textContent = `${state.attempts.length} total`;
        $("#attempt-list").innerHTML = state.attempts.length ? state.attempts.map(attempt => `
            <article class="assessment-attempt-row"><div><strong>${esc(attempt.full_name)}</strong><small>${esc(attempt.email)} · ${esc(attempt.started_at)}</small></div><span class="assessment-status-pill" data-status="${esc(attempt.status)}">${esc(attempt.status.replaceAll("_", " "))}</span><span>${attempt.score === null ? "—" : `${Number(attempt.score).toFixed(1)}%`}</span><span>${attempt.violation_count}/${state.selected.max_violations || 3} violations</span><button type="button" class="admin-button admin-button-secondary" data-view-attempt="${attempt.id}">Review</button></article>`).join("") : '<p class="assessment-muted">No student attempts yet.</p>';
    }
    function formatStudentAnswer(answer) {
        if (Array.isArray(answer)) return answer.join(", ");
        return answer === null || answer === undefined ? "No answer" : String(answer);
    }
    async function viewAttempt(attemptId) {
        const data = await request(api("attempt-detail", { attempt_id: attemptId }));
        const attempt = data.attempt;
        const answers = data.answers || {};
        const key = data.answer_key || {};
        const questions = (data.questions || []).map((question, index) => {
            const answer = answers[question.question_id]?.answer;
            const answerText = formatStudentAnswer(answer);
            const keyRow = key[question.question_id];
            const correctText = keyRow?.correct_option_id || (keyRow?.correct_option_ids || []).join(", ") || "Mentor review";
            const choices = question.options?.length ? `<ul>${question.options.map(option => `<li>${esc(option.text)} <small>${esc(option.option_id === correctText || (Array.isArray(keyRow?.correct_option_ids) && keyRow.correct_option_ids.includes(option.option_id)) ? "Correct answer" : "")}</small></li>`).join("")}</ul>` : "";
            return `<article class="attempt-question"><h3>${index + 1}. ${esc(question.question_text)}</h3>${choices}<p><strong>Student response:</strong> ${esc(answerText)}${answers[question.question_id]?.flagged ? " · Flagged for review" : ""}</p>${keyRow?.explanation ? `<details><summary>Answer explanation</summary><p>${esc(keyRow.explanation)}</p></details>` : ""}</article>`;
        }).join("");
        const violations = (data.violations || []).map(row => `<li><strong>${esc(row.violation_type)}</strong> · ${esc(row.occurred_at)}${row.details ? `<p>${esc(row.details)}</p>` : ""}</li>`).join("") || "<li>No logged events.</li>";
        const canGrade = ["under_review", "submitted", "auto_submitted_timeout", "auto_submitted_violations"].includes(attempt.status);
        $("#attempt-detail-content").innerHTML = `<div class="attempt-meta"><p><strong>${esc(attempt.full_name)}</strong> · ${esc(attempt.email)}</p><p>Status: ${esc(attempt.status)} · Score: ${attempt.score === null ? "Not graded" : `${Number(attempt.score).toFixed(1)}%`}</p><p>Started ${esc(attempt.started_at)} · Ended ${esc(attempt.submitted_at || "Still active")}</p><p>Submission reason: ${esc(attempt.submission_reason || "—")}</p></div><div class="attempt-question-list">${questions}</div><section class="attempt-event-log"><h3>Policy and technical events</h3><ul>${violations}</ul></section>${canGrade ? `<form id="attempt-grade-form" data-attempt-id="${attempt.id}" class="attempt-review-form"><h3>Grade and review</h3><label>Score (%)<input name="score" type="number" min="0" max="100" step="0.01" required value="${attempt.score === null ? "" : esc(attempt.score)}"></label><label>Review notes<textarea name="review_notes" maxlength="5000">${esc(attempt.review_notes || "")}</textarea></label><button class="admin-button admin-button-primary" type="submit">Save grade</button></form><form id="attempt-reset-form" data-attempt-id="${attempt.id}" class="attempt-review-form"><h3>Reset for a verified technical failure</h3><label>Reset reason<textarea name="reason" minlength="5" maxlength="1000" required placeholder="Describe the technical failure and why a retry is justified."></textarea></label><button class="admin-button admin-button-danger" type="submit">Reset attempt</button></form>` : ""}`;
        $("#attempt-detail-heading").textContent = `Attempt #${attempt.id}`;
        $("#attempt-detail").hidden = false;
        $("#attempt-detail").scrollIntoView({ behavior: "smooth", block: "start" });
    }
    async function saveSettings(event) {
        event.preventDefault();
        if (!state.selected) return;
        const formData = new FormData(form);
        const payload = {
            project_id: state.selected.project_id, item_key: state.selected.stable_key,
            status: formData.get("status"), duration_minutes: formData.get("duration_minutes") ? Number(formData.get("duration_minutes")) : null,
            available_from: utcDateTime(formData.get("available_from")), deadline_at: utcDateTime(formData.get("deadline_at")),
            max_attempts: Number(formData.get("max_attempts")), max_violations: Number(formData.get("max_violations")),
            show_score_on_submit: formData.has("show_score_on_submit"), log_resume_as_violation: formData.has("log_resume_as_violation")
        };
        try {
            await request(api("save-settings"), { method: "POST", body: JSON.stringify(payload) });
            toast("Assessment settings saved.");
            await loadAssessments(rowKey(state.selected));
        } catch (error) { toast(error.message, true); }
    }
    async function handleReviewSubmit(event) {
        const gradeForm = event.target.closest("#attempt-grade-form");
        if (gradeForm) {
            event.preventDefault();
            const data = new FormData(gradeForm);
            try {
                await request(api("grade"), { method: "POST", body: JSON.stringify({ attempt_id: Number(gradeForm.dataset.attemptId), score: Number(data.get("score")), review_notes: data.get("review_notes") }) });
                toast("Assessment grade saved."); await loadAttempts(); await viewAttempt(gradeForm.dataset.attemptId);
            } catch (error) { toast(error.message, true); }
        }
        const resetForm = event.target.closest("#attempt-reset-form");
        if (resetForm) {
            event.preventDefault();
            const reason = new FormData(resetForm).get("reason");
            if (!window.confirm("Reset this attempt and allow a replacement attempt if attempts remain?")) return;
            try {
                await request(api("reset-attempt"), { method: "POST", body: JSON.stringify({ attempt_id: Number(resetForm.dataset.attemptId), reason }) });
                toast("Attempt reset for a recorded technical issue."); $("#attempt-detail").hidden = true; await loadAttempts();
            } catch (error) { toast(error.message, true); }
        }
    }
    $("#assessment-select").addEventListener("change", async event => {
        const row = state.rows.find(candidate => rowKey(candidate) === event.target.value);
        if (row) { try { await selectAssessment(row); } catch (error) { toast(error.message, true); } }
    });
    $("#refresh-assessments").addEventListener("click", () => loadAssessments(state.selected ? rowKey(state.selected) : null).catch(error => toast(error.message, true)));
    $("#attempt-list").addEventListener("click", event => {
        const button = event.target.closest("[data-view-attempt]");
        if (button) viewAttempt(button.dataset.viewAttempt).catch(error => toast(error.message, true));
    });
    $("#attempt-detail").addEventListener("click", event => { if (event.target.closest("#close-attempt-detail")) $("#attempt-detail").hidden = true; });
    form.addEventListener("submit", saveSettings);
    $("#attempt-detail-content").addEventListener("submit", handleReviewSubmit);
    loadAssessments().catch(error => { inform(error.message, true); $("#assessment-select").innerHTML = '<option value="">Assessments could not be loaded</option>'; });
})();
