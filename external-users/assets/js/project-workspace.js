"use strict";

(() => {
    const params = new URLSearchParams(location.search);
    const projectId = params.get("project");
    const API = "../api/learning-workspace.php";
    const FILE_API = "../api/project-file.php";
    const PROGRESS_API = "../api/learning-progress.php";
    const NOTES_API = "../api/learning-notes.php";
    const $ = (selector, root = document) => root.querySelector(selector);
    const esc = value => String(value ?? "").replace(/[&<>"']/g, character => ({
        "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#39;"
    })[character]);
    const state = { project: null, modules: [], items: [], active: null, tool: "notes", notes: [], workspace: null, sourceCode: null, exam: null };
    const examState = { questions: [], answers: {}, index: 0, attemptId: 0, endsAt: 0, skew: 0, timer: 0, autosave: 0, sync: 0, debounce: 0, captureShieldTimer: 0, violations: 0, maxViolations: 3, busy: false, submitting: false, settings: null, assessmentKey: "", candidate: null, listeners: null, historyGuard: false, saveQueue: Promise.resolve(), lastWarning: 0 };

    function stateMessage(title, detail, link = true) {
        const box = $("#workspace-state");
        $("#learning-viewer").hidden = true;
        box.hidden = false;
        box.innerHTML = `<strong>${esc(title)}</strong><span>${esc(detail)}</span>${link ? '<a class="primary-link" href="my-projects.html">Return to My Learning</a>' : ""}`;
    }
    function flatten(data) {
        const result = [];
        for (const module of data.modules || []) result.push(...(module.items || []));
        result.push(...(data.global_items || []));
        return result.sort((a, b) => Number(a.sort_order) - Number(b.sort_order));
    }
    function itemIcon(type) { return ({ lesson: "R", assignment: "A", assessment: "Q", file: "F" })[type] || "R"; }
    function renderOutline() {
        const nav = $("#course-outline-list");
        if (!state.items.length) {
            $("#outline-state").textContent = "No published learning items are in this package yet.";
            return;
        }
        $("#outline-state").hidden = true;
        const fragments = [];
        for (const module of state.modules) {
            const moduleItems = module.items || [];
            if (!moduleItems.length) continue;
            fragments.push(`<details class="outline-module" open><summary><strong>${esc(module.title)}</strong><span>${moduleItems.length} items</span></summary><div class="outline-items">${moduleItems.map(itemButton).join("")}</div></details>`);
        }
        const globals = state.workspace.global_items || [];
        if (globals.length) fragments.push(`<details class="outline-module" open><summary><strong>Getting started</strong><span>${globals.length} items</span></summary><div class="outline-items">${globals.map(itemButton).join("")}</div></details>`);
        nav.innerHTML = fragments.join("");
        updateOutlineState();
    }
    function itemButton(item) {
        const active = state.active?.stable_key === item.stable_key;
        const status = item.progress_status === "completed" ? "✓" : item.locked ? "🔒" : "";
        const duration = item.estimated_minutes ? ` · ${item.estimated_minutes} min` : "";
        return `<button class="outline-item${active ? " is-active" : ""}" type="button" data-item-key="${esc(item.stable_key)}" ${item.locked ? "disabled" : ""} ${active ? 'aria-current="page"' : ""}><span class="outline-icon" aria-hidden="true">${itemIcon(item.item_kind)}</span><span class="outline-copy"><strong>${esc(item.display_title)}</strong><small>${esc(item.item_kind)}${duration}</small></span><span class="outline-status" aria-label="${item.progress_status === "completed" ? "Completed" : item.locked ? "Locked" : "Not completed"}">${status}</span></button>`;
    }
    function updateOutlineState() {
        document.querySelectorAll("[data-item-key]").forEach(button => {
            const selected = button.dataset.itemKey === state.active?.stable_key;
            button.classList.toggle("is-active", selected);
            if (selected) button.setAttribute("aria-current", "page"); else button.removeAttribute("aria-current");
        });
    }
    function setItemUrl(item, replace = false) {
        const url = new URL(location.href);
        if (item) url.searchParams.set("item", item.stable_key);
        else url.searchParams.delete("item");
        history[replace ? "replaceState" : "pushState"]({ project: projectId, item: item?.stable_key || null }, "", url);
    }
    function endpointUrl(key, download = false) {
        const url = new URL(FILE_API, location.href);
        url.searchParams.set("project", projectId);
        url.searchParams.set("path", key);
        if (download) url.searchParams.set("download", "1");
        return url.href;
    }
    function endpointPathUrl(key) {
        const encodedPath = String(key).split("/").map(segment => encodeURIComponent(segment)).join("/");
        return new URL(`../api/package-file/${encodeURIComponent(projectId)}/${encodedPath}`, location.href).href;
    }
    async function request(url, options = {}) {
        const response = await fetch(url, { credentials: "same-origin", cache: "no-store", ...options, headers: { Accept: "application/json", ...(options.body ? { "Content-Type": "application/json" } : {}), ...(options.headers || {}) } });
        const data = await response.json().catch(() => ({}));
        if (!response.ok || data.success === false) {
            const error = new Error(data.message || `Request failed (${response.status}).`);
            error.status = response.status; error.code = data.code; throw error;
        }
        return data;
    }
    async function markOpen(item, position = 0) {
        try { await request(PROGRESS_API, { method: "POST", body: JSON.stringify({ project_id: Number(projectId), item_key: item.stable_key, action: "open", position_seconds: position }) }); }
        catch (error) { if (error.status === 403 || error.status === 423) stateMessage(error.message, error.message, true); }
    }
    function resolveRelative(current, reference) {
        const clean = String(reference || "").trim();
        if (!clean || clean.startsWith("#") || /^(https?:|mailto:|data:)/i.test(clean)) return clean;
        const base = current.split("/"); base.pop();
        for (const part of clean.split(/[?#]/)[0].replace(/\\/g, "/").split("/")) {
            if (!part || part === ".") continue;
            if (part === "..") { if (base.length) base.pop(); else return ""; }
            else base.push(part);
        }
        return base.join("/");
    }
    function inlineMarkdown(value, currentKey) {
        let out = "", index = 0;
        const pattern = /(!?)\[([^\]]*)\]\(([^)]+)\)|`([^`]+)`/g;
        for (const match of value.matchAll(pattern)) {
            out += esc(value.slice(index, match.index)); index = match.index + match[0].length;
            if (match[4] !== undefined) { out += `<code>${esc(match[4])}</code>`; continue; }
            const isImage = match[1] === "!";
            const target = match[3].trim();
            if (/^https?:\/\//i.test(target)) {
                const safe = esc(target);
                out += isImage ? `<img loading="lazy" alt="${esc(match[2])}" src="${safe}">` : `<a href="${safe}" target="_blank" rel="noopener noreferrer">${esc(match[2])}</a>`;
            } else {
                const resolved = resolveRelative(currentKey, target);
                if (!resolved) { out += esc(match[2]); continue; }
                const src = endpointUrl(resolved);
                out += isImage ? `<img loading="lazy" alt="${esc(match[2])}" src="${esc(src)}">` : `<a href="${esc(src)}" target="_blank" rel="noopener">${esc(match[2])}</a>`;
            }
        }
        out += esc(value.slice(index));
        return out.replace(/\*\*([^*]+)\*\*/g, "<strong>$1</strong>").replace(/\*([^*]+)\*/g, "<em>$1</em>");
    }
    function renderMarkdown(text, item) {
        const lines = String(text).replace(/\r\n/g, "\n").split("\n");
        const out = []; let paragraph = [], list = null, code = null;
        const flushParagraph = () => { if (paragraph.length) { out.push(`<p>${paragraph.map(line => inlineMarkdown(line, item.stable_key)).join("<br>")}</p>`); paragraph = []; } };
        const flushList = () => { if (list) { out.push(`</${list}>`); list = null; } };
        for (let lineIndex = 0; lineIndex < lines.length; lineIndex++) {
            const line = lines[lineIndex];
            if (code !== null) {
                if (/^\s*```/.test(line)) { out.push(`<pre><code>${esc(code.join("\n"))}</code></pre>`); code = null; }
                else code.push(line);
                continue;
            }
            if (/^\s*```/.test(line)) { flushParagraph(); flushList(); code = []; continue; }
            const heading = line.match(/^(#{1,6})\s+(.+)$/);
            if (heading) { flushParagraph(); flushList(); const level = heading[1].length; out.push(`<h${level}>${inlineMarkdown(heading[2], item.stable_key)}</h${level}>`); continue; }
            if (line.includes("|") && /^\s*\|?\s*:?-{3,}/.test(lines[lineIndex + 1] || "")) {
                flushParagraph(); flushList();
                const cells = row => row.trim().replace(/^\|/, "").replace(/\|$/, "").split("|").map(cell => cell.trim());
                const headers = cells(line);
                lineIndex += 1;
                const bodyRows = [];
                while (lineIndex + 1 < lines.length && lines[lineIndex + 1].includes("|")) bodyRows.push(cells(lines[++lineIndex]));
                out.push(`<div class="markdown-table-scroll"><table><thead><tr>${headers.map(cell => `<th>${inlineMarkdown(cell, item.stable_key)}</th>`).join("")}</tr></thead><tbody>${bodyRows.map(row => `<tr>${headers.map((_, cellIndex) => `<td>${inlineMarkdown(row[cellIndex] || "", item.stable_key)}</td>`).join("")}</tr>`).join("")}</tbody></table></div>`);
                continue;
            }
            const bullet = line.match(/^\s*[-*+]\s+(.+)$/);
            const ordered = line.match(/^\s*\d+[.)]\s+(.+)$/);
            if (bullet || ordered) {
                flushParagraph(); const type = bullet ? "ul" : "ol";
                if (list !== type) { flushList(); list = type; out.push(`<${type}>`); }
                out.push(`<li>${inlineMarkdown((bullet || ordered)[1], item.stable_key)}</li>`); continue;
            }
            if (/^\s*>/.test(line)) { flushParagraph(); flushList(); out.push(`<blockquote>${inlineMarkdown(line.replace(/^\s*>\s?/, ""), item.stable_key)}</blockquote>`); continue; }
            if (!line.trim()) { flushParagraph(); flushList(); continue; }
            paragraph.push(line);
        }
        if (code !== null) out.push(`<pre><code>${esc(code.join("\n"))}</code></pre>`);
        flushParagraph(); flushList();
        return out.join("\n");
    }
    function csvTable(text) {
        const rows = String(text).trim().split(/\r?\n/).map(line => line.split(","));
        if (!rows.length) return "";
        return `<div class="csv-scroll"><table><thead><tr>${rows[0].map(cell => `<th>${esc(cell)}</th>`).join("")}</tr></thead><tbody>${rows.slice(1).map(row => `<tr>${row.map(cell => `<td>${esc(cell)}</td>`).join("")}</tr>`).join("")}</tbody></table></div>`;
    }
    function highlightCode(source, path) {
        const extension = String(path).split(".").pop().toLowerCase();
        const tokens = /("(?:\\.|[^"\\])*"|'(?:\\.|[^'\\])*'|`(?:\\.|[^`\\])*`|\/\/[^\n]*|#[^\n]*|\b(?:const|let|var|function|return|if|else|for|while|class|def|import|from|as|try|catch|throw|new|async|await|true|false|null|None|print|public|private|static|SELECT|FROM|WHERE|INSERT|UPDATE|DELETE)\b|\b\d+(?:\.\d+)?\b)/gi;
        let output = "", cursor = 0;
        for (const match of String(source).matchAll(tokens)) {
            output += esc(source.slice(cursor, match.index));
            const token = match[0];
            const type = /^(\/\/|#)/.test(token) ? "comment" : /^['"`]/.test(token) ? "string" : /^\d/.test(token) ? "number" : "keyword";
            output += `<span class="syntax-${type}">${esc(token)}</span>`;
            cursor = match.index + token.length;
        }
        return output + esc(String(source).slice(cursor));
    }
    function notebookView(text) {
        const notebook = JSON.parse(text);
        return (notebook.cells || []).map(cell => {
            const source = Array.isArray(cell.source) ? cell.source.join("") : String(cell.source || "");
            const outputs = (cell.outputs || []).map(output => {
                const data = output.data || {};
                const textOutput = data["text/plain"] || output.text || "";
                return `<pre class="notebook-output">${esc(Array.isArray(textOutput) ? textOutput.join("") : textOutput)}</pre>`;
            }).join("");
            return `<section class="notebook-cell"><small>${esc(cell.cell_type || "cell")}</small><pre><code>${esc(source)}</code></pre>${outputs}</section>`;
        }).join("");
    }
    async function renderContent(item) {
        const target = $("#item-content");
        if (item.item_kind === "assessment") {
            target.innerHTML = `<section class="assessment-start-card"><span class="eyebrow">ASSESSMENT</span><h2>${esc(item.display_title)}</h2><p>Assessment questions stay hidden until you choose to start.</p><button class="primary-link" type="button" data-start-assessment="${esc(item.stable_key)}">View assessment details</button></section>`;
            return;
        }
        target.innerHTML = `<p class="workspace-state">Loading item content…</p>`;
        const url = endpointUrl(item.stable_key);
        if (["lesson", "assignment", "assessment", "file"].includes(item.item_kind) && item.content_type.includes("text/html")) {
            target.innerHTML = `<iframe title="${esc(item.display_title)}" sandbox="" referrerpolicy="no-referrer" src="${esc(endpointPathUrl(item.stable_key))}"></iframe>`;
            return;
        }
        if (item.content_type.startsWith("image/")) { target.innerHTML = `<img src="${esc(url)}" alt="${esc(item.display_title)}">`; return; }
        if (item.content_type.startsWith("video/")) {
            target.innerHTML = `<video controls preload="metadata" src="${esc(url)}"></video>`;
            const video = $("video", target); let lastSavedAt = 0, completed = false;
            video.addEventListener("loadedmetadata", () => {
                const saved = Number(item.last_position_seconds || 0);
                if (saved > 0 && saved < video.duration) video.currentTime = saved;
            });
            video.addEventListener("timeupdate", () => {
                if (!completed && video.duration > 0 && video.currentTime / video.duration >= 0.9) {
                    completed = true; completeCurrent(); return;
                }
                if (video.currentTime - lastSavedAt >= 15) {
                    lastSavedAt = video.currentTime;
                    request(PROGRESS_API, { method: "POST", body: JSON.stringify({ project_id: Number(projectId), item_key: item.stable_key, action: "position", position_seconds: Math.floor(video.currentTime) }) }).catch(() => {});
                }
            });
            video.addEventListener("ended", () => { if (!completed) { completed = true; completeCurrent(); } });
            return;
        }
        if (item.content_type.startsWith("audio/")) { target.innerHTML = `<audio controls preload="metadata" src="${esc(url)}"></audio>`; return; }
        if (item.content_type === "application/pdf") { target.innerHTML = `<object data="${esc(url)}" type="application/pdf" aria-label="${esc(item.display_title)}"><a href="${esc(endpointUrl(item.stable_key, true))}">Download PDF</a></object><p><a href="${esc(endpointUrl(item.stable_key, true))}">Download PDF</a></p>`; return; }
        const response = await fetch(url, { credentials: "same-origin", cache: "no-store" });
        if (!response.ok) { const error = await response.json().catch(() => ({})); throw new Error(error.message || "This item could not be loaded."); }
        const text = await response.text();
        if (item.content_type.startsWith("text/markdown")) target.innerHTML = renderMarkdown(text, item);
        else if (item.content_type.startsWith("text/csv")) target.innerHTML = csvTable(text);
        else if (item.content_type === "application/x-ipynb+json") target.innerHTML = notebookView(text) + `<p><a href="${esc(endpointUrl(item.stable_key, true))}">Download notebook</a></p>`;
        else if (item.content_type.startsWith("application/json") && item.item_kind === "assessment") target.textContent = "Assessment questions are available after you start the assessment.";
        else target.innerHTML = `<pre><code>${highlightCode(text, item.relative_path)}</code></pre><button class="secondary-button" type="button" data-copy-content>Copy content</button>`;
    }
    async function renderAssignmentPanel(item) {
        if (item.item_kind !== "assignment") return;
        const target = $("#item-content");
        try {
            const response = await fetch(`../api/learning-submissions.php?project=${encodeURIComponent(projectId)}&item=${encodeURIComponent(item.stable_key)}`, { credentials: "same-origin", cache: "no-store", headers: { Accept: "application/json" } });
            const data = await response.json();
            if (!response.ok || !data.success) throw new Error(data.message || "Unable to load submission status.");
            const submission = data.submission;
            const panel = document.createElement("section");
            panel.className = "assignment-submit-panel";
            panel.innerHTML = `<h2>Your submission</h2>${submission ? `<p class="assignment-status">Status: ${esc(submission.status)} · Submitted ${esc(submission.submitted_at || "")}</p>${submission.file_url ? `<a href="${esc(submission.file_url)}">Download submitted file: ${esc(submission.original_filename)}</a>` : ""}<p>${esc(submission.response_text || "")}</p>` : "<p>Submit a file, link, or written response for review.</p>"}<form id="assignment-submit-form" enctype="multipart/form-data"><label for="assignment-link">Project link</label><input id="assignment-link" type="url" name="link" maxlength="2000" placeholder="https://…"><label for="assignment-file">File (up to 10 MB)</label><input id="assignment-file" type="file" name="submission_file" accept=".zip,.pdf,.txt,.md,.py,.js,.ipynb,.csv,.docx,.pptx,.xlsx,.jpg,.jpeg,.png"><label for="assignment-response">Written response</label><textarea id="assignment-response" name="response_text" maxlength="10000" placeholder="Add a note for your reviewer…"></textarea><button class="secondary-button" type="submit">${submission ? "Update submission" : "Submit for review"}</button><p id="assignment-submit-status" role="status"></p></form>`;
            target.append(panel);
        } catch (error) {
            const message = document.createElement("p"); message.className = "workspace-state"; message.textContent = error.message || "Submission details are unavailable."; target.append(message);
        }
    }
    async function chooseItem(item, push = true) {
        if (!item || item.locked) return;
        state.active = item; setItemUrl(item, !push); updateOutlineState();
        $("#workspace-state").hidden = true; $("#learning-viewer").hidden = false;
        $("#learning-item-title").textContent = item.display_title;
        $("#learning-item-type").textContent = item.item_kind;
        $("#learning-item-module").textContent = item.module_title || "Project resource";
        $("#item-location").textContent = item.module_title || "Project resources";
        $("#mark-complete").hidden = item.item_kind === "assessment";
        $("#mark-complete").textContent = item.progress_status === "completed" ? "Completed âœ“" : "Mark as complete";
        $("#mark-complete").disabled = item.progress_status === "completed";
        $("#learning-save-status").textContent = "";
        closeDrawer();
        await markOpen(item, item.last_position_seconds || 0);
        try { await renderContent(item); await renderAssignmentPanel(item); }
        catch (error) { $("#item-content").textContent = error.message || "Content could not be loaded."; }
        await loadNotes();
    }
    async function loadWorkspace() {
        if (!/^\d+$/.test(projectId || "")) { stateMessage("Project not found", "Open a project from My Learning to start."); return; }
        try {
            const response = await fetch(`${API}?project=${encodeURIComponent(projectId)}`, { credentials: "same-origin", cache: "no-store", headers: { Accept: "application/json" } });
            const data = await response.json();
            if (response.status === 401) { location.replace("../../pages/login.html"); return; }
            if (response.status === 403) {
                stateMessage(data.code === "access_expired" ? "Project access has expired" : "Project access required", data.message || "This project is not available in your account.");
                return;
            }
            if (!response.ok || !data.success) throw new Error(data.message || "Unable to load project.");
            state.workspace = data;
            if (data.content_status === "preparing") {
                $("#workspace-project-title").textContent = data.project.title;
                $("#outline-project-title").textContent = data.project.title;
                stateMessage("Content is being prepared", "The learning package for this project is not published yet."); return;
            }
            state.project = data.project; state.modules = data.modules || []; state.items = flatten(data); state.sourceCode = data.source_code || null;
            $("#workspace-project-title").textContent = data.project.title;
            $("#outline-project-title").textContent = data.project.title;
            $("#workspace-access-label").textContent = `Access until ${new Intl.DateTimeFormat(undefined, { dateStyle: "medium" }).format(new Date(`${data.access.expires_at.replace(" ", "T")}Z`))}`;
            const done = data.today?.completed_items || 0, goal = data.today?.goal || 1;
            $("#today-goal-count").textContent = `${done} / ${goal} items`;
            $("#today-goal-progress").style.width = `${Math.min(100, done * 100 / goal)}%`;
            renderOutline();
            if (!state.items.length) { stateMessage("No learning items yet", "The published package does not contain lessons or assessments."); renderTools(); return; }
            const requested = new URLSearchParams(location.search).get("item");
            let item = state.items.find(candidate => candidate.stable_key === requested && !candidate.locked);
            if (!item) item = state.items.find(candidate => !candidate.locked && candidate.progress_status !== "completed") || state.items.find(candidate => !candidate.locked);
            if (item) await chooseItem(item, false);
            renderTools();
        } catch (error) {
            stateMessage(error.message || "The workspace could not be loaded.", "Refresh the page to try again.");
        }
    }
    async function completeCurrent() {
        if (!state.active || state.active.item_kind === "assessment") return;
        const button = $("#mark-complete"); button.disabled = true;
        const currentIndex = state.items.findIndex(item => item.stable_key === state.active.stable_key);
        $("#learning-save-status").textContent = "Saving progress…";
        try {
            await request(PROGRESS_API, { method: "POST", body: JSON.stringify({ project_id: Number(projectId), item_key: state.active.stable_key, action: "complete" }) });
            $("#learning-save-status").textContent = "Progress saved.";
            setItemUrl(null, true);
            await loadWorkspace();
            const next = state.items.slice(currentIndex + 1).find(item => !item.locked && item.progress_status !== "completed");
            if (next) await chooseItem(next, false);
        } catch (error) {
            button.disabled = false; $("#learning-save-status").textContent = error.message || "Progress could not be saved.";
        }
    }
    async function nextItem() {
        const current = state.items.findIndex(item => item.stable_key === state.active?.stable_key);
        if (state.active?.progress_status !== "completed" && state.active?.item_kind !== "assessment") { await completeCurrent(); return; }
        const next = state.items.slice(current + 1).find(item => !item.locked && item.progress_status !== "completed") || state.items.slice(current + 1).find(item => !item.locked);
        if (next) await chooseItem(next);
    }
    function outlineDrawer(open) {
        $("#workspace-outline").classList.toggle("is-open", open);
        $("#workspace-overlay").hidden = !open;
        $("#outline-toggle").setAttribute("aria-expanded", String(open));
        document.body.style.overflow = open ? "hidden" : "";
    }
    function closeDrawer() { if (innerWidth <= 760) outlineDrawer(false); }
    async function loadNotes() {
        if (!state.active) return;
        try {
            const response = await fetch(`${NOTES_API}?project=${encodeURIComponent(projectId)}&item=${encodeURIComponent(state.active.stable_key)}`, { credentials: "same-origin", cache: "no-store", headers: { Accept: "application/json" } });
            const data = await response.json();
            if (response.ok && data.success) { state.notes = data.notes || []; if (state.tool === "notes") renderTools(); }
        } catch { /* The rest of the lesson remains usable if notes are unavailable. */ }
    }
    function renderNotes() {
        const notes = state.notes.map(note => `<article class="tool-note"><p>${esc(note.body)}</p>${note.video_timestamp_seconds !== null ? `<small>${Math.floor(note.video_timestamp_seconds / 60)}:${String(note.video_timestamp_seconds % 60).padStart(2, "0")}</small>` : ""}<div class="tool-note-actions"><button type="button" data-edit-note="${note.id}">Edit</button><button type="button" data-delete-note="${note.id}">Delete</button></div></article>`).join("");
        return `<h2>Notes</h2><form id="learning-note-form"><label class="visually-hidden" for="learning-note-text">Write a note</label><textarea id="learning-note-text" maxlength="10000" placeholder="Save a note for this item…"></textarea><input id="learning-note-time" type="number" min="0" max="86400" placeholder="Video timestamp in seconds (optional)"><button class="secondary-button" type="submit">Save note</button><p id="note-status" role="status"></p></form><div class="learning-notes-list">${notes || `<p class="workspace-state">No notes on this item yet.</p>`}</div>`;
    }
    function renderTools() {
        const panel = $("#tool-panel");
        document.querySelectorAll("[data-tool-tab]").forEach(button => button.setAttribute("aria-selected", String(button.dataset.toolTab === state.tool)));
        if (state.tool === "notes") panel.innerHTML = renderNotes();
        else panel.innerHTML = `<h2>Transcript</h2><p class="workspace-state">A transcript is not provided for this item.</p>`;
        const sourceCard = $("#source-code-card");
        const sourceLink = $("#source-code-download");
        const sourceDetail = $("#source-code-detail");
        const executionLink = $("#learn-execution-link");
        sourceCard.hidden = false;
        const executionUrl = new URL("project-execution.html", location.href);
        executionUrl.searchParams.set("project", String(projectId));
        if (state.active?.stable_key) executionUrl.searchParams.set("item", state.active.stable_key);
        executionLink.href = executionUrl.href;
        executionLink.hidden = false;
        if (state.sourceCode) {
            sourceDetail.textContent = `${state.sourceCode.filename} · ${formatBytes(state.sourceCode.size_bytes)}`;
            sourceLink.href = state.sourceCode.download_url;
            sourceLink.hidden = false;
            sourceCard.classList.remove("is-unavailable");
        } else {
            sourceDetail.textContent = "Source code has not been added for this project yet.";
            sourceLink.hidden = true;
            sourceCard.classList.add("is-unavailable");
        }
    }
    function formatBytes(value) {
        const bytes = Number(value) || 0;
        if (bytes < 1024) return `${bytes} B`;
        if (bytes < 1024 * 1024) return `${(bytes / 1024).toFixed(1)} KB`;
        return `${(bytes / (1024 * 1024)).toFixed(1)} MB`;
    }
    async function saveNote(event) {
        event.preventDefault();
        const body = $("#learning-note-text").value.trim();
        if (!body || !state.active) return;
        const editId = $("#learning-note-form").dataset.editId;
        const timestampValue = $("#learning-note-time").value;
        const payload = { project_id: Number(projectId), item_key: state.active.stable_key, body, video_timestamp_seconds: timestampValue === "" ? null : Number(timestampValue) };
        if (editId) payload.note_id = Number(editId);
        const status = $("#note-status"); status.textContent = "Saving…";
        try {
            const response = await fetch(`${NOTES_API}?project=${encodeURIComponent(projectId)}`, { method: "POST", credentials: "same-origin", headers: { Accept: "application/json", "Content-Type": "application/json" }, body: JSON.stringify(payload) });
            const result = await response.json(); if (!response.ok || !result.success) throw new Error(result.message || "Unable to save note.");
            await loadNotes(); renderTools();
        } catch (error) { status.textContent = error.message || "Unable to save note."; }
    }
    async function submitAssignment(event) {
        event.preventDefault();
        if (!state.active) return;
        const form = event.target;
        const status = $("#assignment-submit-status", form);
        const button = $("button[type='submit']", form);
        button.disabled = true; status.textContent = "Submitting…";
        const payload = new FormData(form);
        payload.set("project_id", projectId);
        payload.set("item_key", state.active.stable_key);
        try {
            const response = await fetch(`../api/learning-submissions.php?project=${encodeURIComponent(projectId)}`, { method: "POST", credentials: "same-origin", body: payload, headers: { Accept: "application/json" } });
            const result = await response.json();
            if (!response.ok || !result.success) throw new Error(result.message || "Unable to submit assignment.");
            await request(PROGRESS_API, { method: "POST", body: JSON.stringify({ project_id: Number(projectId), item_key: state.active.stable_key, action: "complete" }) });
            await loadWorkspace();
        } catch (error) { button.disabled = false; status.textContent = error.message || "Unable to submit assignment."; }
    }
    async function deleteNote(noteId) {
        try {
            const response = await fetch(`${NOTES_API}?project=${encodeURIComponent(projectId)}`, { method: "DELETE", credentials: "same-origin", headers: { Accept: "application/json", "Content-Type": "application/json" }, body: JSON.stringify({ project_id: Number(projectId), note_id: Number(noteId) }) });
            const result = await response.json(); if (!response.ok || !result.success) throw new Error(result.message || "Unable to delete note.");
            await loadNotes(); renderTools();
        } catch (error) { window.alert(error.message || "Unable to delete note."); }
    }

    const assessmentUrl = key => `../api/assessment-session.php?project=${encodeURIComponent(projectId)}&item=${encodeURIComponent(key)}`;
    async function assessmentRequest(url, body) {
        const response = await fetch(url, { method: body ? "POST" : "GET", credentials: "same-origin", cache: "no-store", headers: { Accept: "application/json", ...(body ? { "Content-Type": "application/json" } : {}) }, ...(body ? { body: JSON.stringify(body) } : {}) });
        const raw = await response.text();
        let data;
        try { data = JSON.parse(raw); }
        catch {
            const error = new Error(`The assessment service returned an unreadable response (HTTP ${response.status}). Refresh the page and retry.`);
            error.status = response.status; throw error;
        }
        if ((!response.ok && !data.terminal) || data.success !== true) {
            const error = new Error(data.message || (response.ok ? "The assessment service returned an incomplete response. Refresh the page and retry." : `Assessment request failed (HTTP ${response.status}).`));
            error.code = data.code || ""; error.status = response.status; throw error;
        }
        return data;
    }
    function examStorageKey(id) { return `foundev-assessment-${projectId}-${id}`; }
    function showExam() { $("#assessment-exam").hidden = false; document.body.classList.add("assessment-locked"); }
    function hideExam() { $("#assessment-exam").hidden = true; $("#assessment-exam").classList.remove("is-capture-shield"); $("#exam-watermark").hidden = true; document.body.classList.remove("assessment-locked"); }
    function showAssessmentResults(review, title, progress = null, certificate = null) {
        if (!review) return false;
        const view = $("#exam-results-view");
        $("#exam-title").textContent = title || "Assessment results";
        $("#exam-start-view").hidden = true; $("#exam-question-view").hidden = true; view.hidden = false;
        const outcomeText = progress?.passed ? (certificate ? "Assessment passed. You have completed the project." : "Assessment passed. The next module is unlocked.") : progress?.failed ? (certificate ? "Three attempts are complete. Your best score is included in your final project score." : "Three attempts are complete. Your best score is recorded and the next module is now unlocked.") : "You need more than 50% to pass. Try again!";
        const bestScore = progress?.best_score ?? review.score;
        view.innerHTML = `<div class="results-kicker">ASSESSMENT REVIEW</div><div class="results-hero"><div class="results-score"><span>THIS ATTEMPT</span><strong>${esc(review.score)}<small>%</small></strong><i style="--score:${Math.max(0,Math.min(100,Number(review.score)||0))}%"></i></div><div class="results-heading"><h2>${progress?.passed ? "Assessment passed" : progress?.failed ? "Assessment complete" : "Keep going"}</h2><p>${esc(outcomeText)}</p>${progress?.retry_available ? `<small>Attempt ${Number(progress.attempts_used)} of ${Number(progress.max_attempts)} · You need more than 50% to pass</small>` : ""}</div></div><div class="assessment-best-result"><span>BEST SCORE RECORDED FOR THIS ASSESSMENT</span><strong>${esc(bestScore)}%</strong></div><div class="results-stats"><div><strong>${Number(review.correct_count)}</strong><span>Correct</span></div><div><strong>${Number(review.wrong_count)}</strong><span>Incorrect</span></div><div><strong>${Number(progress?.attempts_used || 1)}<small> / ${Number(progress?.max_attempts || 3)}</small></strong><span>Attempts used</span></div></div><section class="review-section"><div class="review-section-heading"><div><span>QUESTION BY QUESTION</span><h3>Your answers</h3></div><p>The review shows how your selected answers scored. Correct options are not shown.</p></div>${(review.questions || []).map((question, index) => `<article class="exam-review-item ${question.is_correct ? "is-correct" : "is-wrong"}"><span class="review-question-number">${String(index + 1).padStart(2,"0")}</span><div class="review-question-copy"><h4>${esc(question.question_text)}</h4><p class="exam-review-status">${question.is_correct ? "Correct choice" : "Incorrect choice"}</p><p class="review-your-choice"><span>Your choice</span><strong>${esc((question.selected_answers || []).join(", ") || "No answer selected")}</strong></p>${!question.is_correct && progress?.retry_available ? "<p class=\"exam-try-again\">Try again!</p>" : ""}</div></article>`).join("")}</section><div class="results-actions">${progress?.retry_available ? '<button type="button" class="primary-link" id="exam-retry-button">Try again</button>' : ""}<button type="button" class="secondary-button" id="exam-results-close">Return to project</button></div>${certificate?.certificate_code ? `<p class="exam-certificate-issued">Your project certificate is ready. <a href="../api/certificate.php?code=${encodeURIComponent(certificate.certificate_code)}" target="_blank" rel="noopener">View certificate</a></p>` : ""}`;
        showExam(); document.body.classList.remove("assessment-locked");
        return true;
    }
    function parseServerTime(value) {
        const normalized = typeof value === "string" && /^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d$/.test(value) ? `${value.replace(" ", "T")}Z` : value;
        const parsed = Date.parse(normalized); return Number.isFinite(parsed) ? parsed : Date.now();
    }
    function announceExam(text) { $("#exam-announcement").textContent = text; }
    function isDesktopExamSupported() {
        const mobile = /iPhone|iPad|iPod|Android/i.test(navigator.userAgent) || matchMedia("(max-width: 700px)").matches;
        return !mobile && Boolean(document.documentElement.requestFullscreen && document.fullscreenEnabled);
    }
    async function openAssessmentDetails(key, startFromClick = false) {
        try {
            const data = await assessmentRequest(assessmentUrl(key));
            if (!data.configured) { window.alert(data.message || "Assessment settings are not configured yet."); return; }
            const assessment = data.assessment;
            examState.candidate = data.candidate || null;
            const active = data.active_attempt;
            if (data.terminal_attempt) {
                const final = data.terminal_attempt;
                examState.assessmentKey = key; examState.settings = assessment;
                if (!showAssessmentResults(final.review, assessment.title, final.attempt_progress, final.certificate)) window.alert(`This attempt is ${String(final.status).replaceAll("_", " ")}.${final.score !== null ? ` Score: ${final.score}%.` : ""}`);
                return;
            }
            const title = assessment.title || state.active?.display_title || "Assessment";
            $("#exam-title").textContent = title;
            $("#exam-results-view").hidden = true;
            const startView = $("#exam-start-view");
            const supported = isDesktopExamSupported();
            startView.innerHTML = `<div class="assessment-welcome"><span class="assessment-status-tag">${active ? "IN PROGRESS" : "ASSESSMENT"}</span><h2>${esc(title)}</h2><p>${esc(assessment.instructions || "Take your time, read each question carefully, and submit when you are ready.")}</p></div><div class="assessment-facts"><div><span>TIME LIMIT</span><strong>${Number(assessment.duration_minutes)} <small>minutes</small></strong></div><div><span>QUESTIONS</span><strong>${Number(assessment.question_count)}</strong></div><div><span>ATTEMPTS</span><strong>${Number(assessment.attempts_used)} <small>of ${Number(assessment.max_attempts)}</small></strong></div></div>${data.attempt_progress?.best_score !== null && data.attempt_progress?.best_score !== undefined ? `<div class="assessment-best-result"><span>BEST SCORE SO FAR</span><strong>${esc(data.attempt_progress.best_score)}%</strong></div>` : ""}<div class="assessment-guidance"><strong>Before you begin</strong><ul><li>Your timer continues once started and cannot be paused.</li><li>Stay in fullscreen and keep this assessment window active.</li><li>You need a score above 50% to pass; your best score across attempts is recorded.</li><li>Screen capture cannot be fully blocked by a browser. This assessment uses identity watermarking and capture deterrents.</li></ul></div>${assessment.deadline_at ? `<p class="assessment-deadline">Available until ${esc(assessment.deadline_at)} UTC</p>` : ""}${!supported ? "<p class=\"assessment-alert\" role=\"alert\">Use a desktop or laptop browser with fullscreen support to take this assessment.</p>" : active ? "<button type=\"button\" class=\"primary-link\" id=\"exam-start-button\">Resume assessment</button>" : `<label class="assessment-ack"><input type="checkbox" id="exam-understood"><span>I understand the assessment rules.</span></label><button type="button" class="primary-link" id="exam-start-button" disabled>${data.can_start ? "Start assessment" : "Assessment unavailable"}</button>${!data.can_start ? "<p class=\"assessment-alert\">This assessment is not currently available or all attempts have been used.</p>" : ""}`}`;
            startView.insertAdjacentHTML("beforeend", '<p><button type="button" class="secondary-button" id="exam-close">Return to project</button></p>');
            startView.hidden = false; $("#exam-question-view").hidden = true; showExam();
            const understood = $("#exam-understood");
            if (understood) understood.addEventListener("change", () => { $("#exam-start-button").disabled = !understood.checked || !data.can_start; });
            $("#exam-start-button")?.addEventListener("click", () => startExam(key, active, assessment));
            if (startFromClick) startView.focus?.();
        } catch (error) { window.alert(error.message || "Unable to open this assessment."); }
    }
    async function startExam(key, active, settings) {
        examState.settings = settings; examState.assessmentKey = key;
        const button = $("#exam-start-button, #exam-retry-button"); if (!button || button.disabled || examState.busy) return;
        if (!isDesktopExamSupported()) return;
        const wasReviewVisible = !$("#exam-results-view").hidden;
        examState.busy = true; button.disabled = true;
        try {
            // Fullscreen must be requested directly from this user gesture; browsers cannot provide a true device lock.
            await document.documentElement.requestFullscreen();
            const data = await assessmentRequest(assessmentUrl(key), { action: "start" });
            if (data.terminal || !data.attempt) { await releaseLock(); await openAssessmentDetails(key, true); return; }
            examState.attemptId = Number(data.attempt.id); examState.questions = data.questions || []; examState.answers = data.attempt.answers || {};
            $("#exam-retry-error")?.remove();
            examState.endsAt = parseServerTime(data.attempt.ends_at); examState.skew = parseServerTime(data.server_time) - Date.now();
            examState.violations = Number(data.attempt.violation_count || 0); examState.maxViolations = Number(data.attempt.max_violations || settings.max_violations || 3);
            renderExamWatermark(Number(data.attempt.id));
            const backup = JSON.parse(localStorage.getItem(examStorageKey(examState.attemptId)) || "{}");
            for (const [qid, value] of Object.entries(backup)) if (!examState.answers[qid]) examState.answers[qid] = value;
            examState.index = Math.max(0, Math.min(examState.questions.length - 1, Number(sessionStorage.getItem(examStorageKey(examState.attemptId) + "-index") || 0)));
            $("#exam-results-view").hidden = true; $("#exam-start-view").hidden = true; $("#exam-question-view").hidden = false; showExam();
            renderExam(); installExamLock(); startExamTimers();
            if (active && settings.resume_violation) await logExamViolation("resume");
        } catch (error) {
            await releaseLock();
            const fallbackView = wasReviewVisible ? $("#exam-results-view") : $("#exam-start-view");
            fallbackView.hidden = false;
            let notice = $("#exam-retry-error");
            if (!notice) { notice = document.createElement("p"); notice.id = "exam-retry-error"; notice.className = "assessment-alert"; notice.setAttribute("role", "alert"); fallbackView.prepend(notice); }
            notice.textContent = error.message || "Could not start the next attempt. Your previous result is still available; please try again.";
            button.disabled = false;
        } finally { examState.busy = false; }
    }
    function renderExam() {
        const question = examState.questions[examState.index];
        const nav = $("#exam-navigator");
        nav.innerHTML = examState.questions.map((q, i) => {
            const answer = examState.answers[q.question_id]; const hasAnswer = answer && answer.answer !== null && answer.answer !== "" && (!Array.isArray(answer.answer) || answer.answer.length > 0);
            return `<button type="button" class="${i === examState.index ? "is-current " : ""}${hasAnswer ? "is-answered " : ""}${answer?.flagged ? "is-flagged" : ""}" data-exam-index="${i}" aria-label="Question ${i + 1}${hasAnswer ? ", answered" : ", unanswered"}${answer?.flagged ? ", flagged" : ""}" aria-current="${i === examState.index ? "true" : "false"}">${i + 1}</button>`;
        }).join("");
        if (!question) { $("#exam-question").textContent = "No supported questions are available."; return; }
        const stored = examState.answers[question.question_id]?.answer;
        const options = question.options || [];
        let answerHtml = "";
        if (options.length) answerHtml = options.map(option => {
            const multiple = question.type === "multiple_choice"; const checked = multiple ? Array.isArray(stored) && stored.includes(option.option_id) : stored === option.option_id;
            return `<label><input type="${multiple ? "checkbox" : "radio"}" name="exam-answer" value="${esc(option.option_id)}" ${checked ? "checked" : ""}> ${esc(option.text)}</label>`;
        }).join("");
        else answerHtml = `<textarea id="exam-text-answer" maxlength="10000" aria-label="Your answer">${esc(typeof stored === "string" ? stored : "")}</textarea>`;
        $("#exam-question").innerHTML = `<p class="eyebrow">QUESTION ${examState.index + 1} OF ${examState.questions.length}</p><h2>${esc(question.question_text)}</h2><div class="exam-answer">${answerHtml}</div>`;
        $("#exam-flag").textContent = examState.answers[question.question_id]?.flagged ? "Remove flag" : "Flag for review";
        $("#exam-previous").disabled = examState.index === 0; $("#exam-next").disabled = examState.index >= examState.questions.length - 1;
        sessionStorage.setItem(examStorageKey(examState.attemptId) + "-index", String(examState.index));
    }
    function renderExamWatermark(attemptId) {
        const watermark = $("#exam-watermark");
        const identity = [examState.candidate?.full_name || examState.candidate?.name, examState.candidate?.email].filter(Boolean).join(" · ");
        const label = `FOUNDEV ASSESSMENT · ${identity || "Authenticated student"} · Attempt ${attemptId}`;
        watermark.replaceChildren();
        for (let i = 0; i < 15; i++) { const mark = document.createElement("span"); mark.textContent = label; watermark.append(mark); }
        watermark.hidden = false;
    }
    function obscureExamCapture() { $("#assessment-exam").classList.add("is-capture-shield"); }
    function restoreExamCapture() {
        if (document.visibilityState === "visible" && document.hasFocus() && document.fullscreenElement) {
            $("#assessment-exam").classList.remove("is-capture-shield");
        }
    }
    function saveCurrentAnswer() {
        const q = examState.questions[examState.index]; if (!q || !examState.attemptId) return;
        const inputs = [...document.querySelectorAll('#exam-question input[name="exam-answer"]')];
        let answer;
        if (inputs.length) answer = q.type === "multiple_choice" ? inputs.filter(input => input.checked).map(input => input.value) : (inputs.find(input => input.checked)?.value || "");
        else answer = $("#exam-text-answer")?.value || "";
        examState.answers[q.question_id] = { ...(examState.answers[q.question_id] || {}), answer };
        localStorage.setItem(examStorageKey(examState.attemptId), JSON.stringify(examState.answers));
        clearTimeout(examState.debounce);
        examState.debounce = setTimeout(() => saveExamAnswer(q.question_id, answer, examState.answers[q.question_id].flagged || false), 450);
        renderExamNavigator();
    }
    function renderExamNavigator() {
        $("#exam-navigator").innerHTML = examState.questions.map((q, i) => {
            const answer = examState.answers[q.question_id]; const hasAnswer = answer && answer.answer !== null && answer.answer !== "" && (!Array.isArray(answer.answer) || answer.answer.length > 0);
            return `<button type="button" class="${i === examState.index ? "is-current " : ""}${hasAnswer ? "is-answered " : ""}${answer?.flagged ? "is-flagged" : ""}" data-exam-index="${i}" aria-label="Question ${i + 1}${hasAnswer ? ", answered" : ", unanswered"}${answer?.flagged ? ", flagged" : ""}" aria-current="${i === examState.index ? "true" : "false"}">${i + 1}</button>`;
        }).join("");
    }
    function saveExamAnswer(questionId, answer, flagged) {
        $("#exam-save-status").textContent = navigator.onLine ? "Saving..." : "Offline, will retry";
        examState.saveQueue = examState.saveQueue.then(async () => {
            if (!navigator.onLine) throw new Error("offline");
            const data = await assessmentRequest("../api/assessment-answer.php", { attempt_id: examState.attemptId, project_id: Number(projectId), question_id: questionId, answer, flagged });
            $("#exam-save-status").textContent = data.saved_at ? `Saved ${new Date(data.saved_at).toLocaleTimeString()}` : "Saved";
        }).catch(error => {
            if (error.code === "attempt_closed" || error.code === "time_expired") { completeExam({ reason: "manual", status: error.status, message: error.message || "This attempt is already closed." }); return; }
            examState.saveFailed = true;
            $("#exam-save-status").textContent = "Offline, will retry";
        });
    }
    async function flushExamAnswers() {
        examState.saveFailed = false;
        for (const q of examState.questions) { const a = examState.answers[q.question_id]; if (a) await saveExamAnswer(q.question_id, a.answer, a.flagged || false); }
        await examState.saveQueue;
        return !examState.saveFailed;
    }
    function installExamLock() {
        const handlers = {
            fullscreenchange: () => { if (!document.fullscreenElement) { obscureExamCapture(); markLockViolation("fullscreen_exit"); } else restoreExamCapture(); },
            visibilitychange: () => { if (document.visibilityState === "hidden") { obscureExamCapture(); markLockViolation("visibility_hidden"); } else restoreExamCapture(); },
            blur: () => { obscureExamCapture(); markLockViolation("window_blur"); },
            focus: restoreExamCapture,
            contextmenu: event => { event.preventDefault(); markLockViolation("context_menu"); },
            copy: event => { event.preventDefault(); markLockViolation("copy_paste"); },
            cut: event => { event.preventDefault(); markLockViolation("copy_paste"); },
            paste: event => { event.preventDefault(); markLockViolation("copy_paste"); },
            keydown: event => {
                const key = String(event.key || "").toLowerCase();
                const captureShortcut = key === "printscreen" || key === "print" || event.code === "PrintScreen"
                    || (event.metaKey && event.shiftKey && ["s", "3", "4", "5"].includes(key));
                if (captureShortcut) {
                    event.preventDefault(); obscureExamCapture(); markLockViolation("screenshot_shortcut");
                    clearTimeout(examState.captureShieldTimer);
                    examState.captureShieldTimer = setTimeout(restoreExamCapture, 1800);
                    return;
                }
                if (key === "f12" || (event.ctrlKey && ["u", "s", "p"].includes(key)) || (event.ctrlKey && event.shiftKey && ["i", "j", "c"].includes(key))) { event.preventDefault(); markLockViolation("blocked_shortcut"); }
            },
            popstate: () => { history.pushState({ exam: true }, "", location.href); markLockViolation("back_navigation"); },
            beforeunload: event => { event.preventDefault(); event.returnValue = ""; }
        };
        examState.listeners = handlers;
        // Capture document visibility/fullscreen events, but let window blur target only the window.
        // Capture-phase blur also sees ordinary focus leaving an input/button, which falsely flagged every answer click.
        Object.entries(handlers).forEach(([name, fn]) => window.addEventListener(name, fn, name !== "blur"));
        history.pushState({ exam: true }, "", location.href); examState.historyGuard = true;
    }
    function removeExamLock() { if (!examState.listeners) return; Object.entries(examState.listeners).forEach(([name, fn]) => window.removeEventListener(name, fn, name !== "blur")); examState.listeners = null; }
    let violationLatch = false;
    async function markLockViolation(type) {
        if (violationLatch || !examState.attemptId || examState.busy) return;
        violationLatch = true; $("#exam-blocker").hidden = false;
        $("#exam-blocker-title").textContent = type === "screenshot_shortcut" ? "Screen capture shortcut detected" : "Return to fullscreen to continue";
        $("#exam-blocker p").textContent = type === "screenshot_shortcut" ? "The question has been obscured and this event recorded. Browser controls cannot block every operating-system capture method." : "Your timer continues while you are away.";
        $("#exam-return-fullscreen").textContent = type === "screenshot_shortcut" ? "Continue assessment" : "Return to assessment";
        setTimeout(() => { violationLatch = false; }, 1800);
        await logExamViolation(type);
    }
    async function logExamViolation(type) {
        try {
            const data = await assessmentRequest("../api/assessment-violation.php", { attempt_id: examState.attemptId, project_id: Number(projectId), type });
            examState.violations = Number(data.violation_count ?? examState.violations);
            if (data.terminal) await completeExam({ reason: "manual", status: data.status, message: data.message });
        } catch { $("#exam-save-status").textContent = "Connection lost; the timer continues"; }
    }
    function startExamTimers() {
        const update = () => {
            const remain = Math.max(0, Math.ceil((examState.endsAt - (Date.now() + examState.skew)) / 1000));
            const mins = Math.floor(remain / 60), secs = remain % 60;
            $("#exam-timer").textContent = `${String(mins).padStart(2, "0")}:${String(secs).padStart(2, "0")}`;
            $("#exam-timer").classList.toggle("is-warning", remain <= 600);
            const threshold = remain <= 60 ? 60 : remain <= 600 ? 600 : 0;
            if (threshold && examState.lastWarning !== threshold) { examState.lastWarning = threshold; announceExam(threshold === 60 ? "One minute remaining." : "Ten minutes remaining."); }
            if (remain <= 0 && !examState.busy) { examState.busy = true; completeExam({ reason: "timeout", message: "Time's up. Your assessment was submitted." }).finally(() => { examState.busy = false; }); }
        };
        update(); examState.timer = setInterval(update, 1000);
        examState.autosave = setInterval(() => flushExamAnswers(), 15000);
        examState.sync = setInterval(async () => { try { const data = await assessmentRequest(assessmentUrl(state.active.stable_key)); examState.skew = parseServerTime(data.server_time) - Date.now(); if (data.terminal_attempt) await completeExam({ reason: "manual", status: data.terminal_attempt.status, message: "This attempt has already ended." }); } catch (error) { if ([401, 403, 404].includes(error.status)) { await releaseLock(); examState.attemptId = 0; window.alert(error.message || "Assessment access is no longer available."); } } }, 30000);
    }
    async function releaseLock() {
        clearInterval(examState.timer); clearInterval(examState.autosave); clearInterval(examState.sync); clearTimeout(examState.debounce);
        clearTimeout(examState.captureShieldTimer); examState.captureShieldTimer = 0;
        examState.timer = examState.autosave = examState.sync = examState.debounce = 0; removeExamLock();
        $("#exam-blocker").hidden = true; $("#exam-confirm").hidden = true; hideExam();
        if (document.fullscreenElement && document.exitFullscreen) { try { await document.exitFullscreen(); } catch {} }
        violationLatch = false;
    }
    async function completeExam(result) {
        if (!examState.attemptId || examState.submitting) return;
        examState.submitting = true; examState.busy = true;
        try {
            if (result.reason === "timeout") await flushExamAnswers();
            let final = result;
            if (result.reason) {
                const retryDelays = [700, 1400, 2800, 5000, 7000];
                let lastError;
                for (let attempt = 0; attempt <= retryDelays.length; attempt++) {
                    try {
                        final = await assessmentRequest("../api/assessment-submit.php", { attempt_id: examState.attemptId, project_id: Number(projectId), reason: result.reason });
                        lastError = null; break;
                    } catch (error) {
                        lastError = error;
                        const retryable = !error.status || error.status >= 500 || error.status === 408 || error.status === 429 || error.code === "timer_running";
                        if (!retryable || attempt === retryDelays.length) throw error;
                        $("#exam-save-status").textContent = `Submission not confirmed. Retrying (${attempt + 1}/${retryDelays.length})...`;
                        await new Promise(resolve => setTimeout(resolve, retryDelays[attempt]));
                    }
                }
                if (lastError) throw lastError;
            }
            await releaseLock(); examState.attemptId = 0;
            const assessmentTitle = state.active?.display_title || "Assessment";
            await loadWorkspace();
            if (!showAssessmentResults(final.review, assessmentTitle, final.attempt_progress, final.certificate)) {
                window.alert(final.message || "Assessment submitted.");
                if (state.active) await chooseItem(state.active, false);
            }
        } catch (error) {
            if (/already closed|already ended|attempt has ended/i.test(error.message)) { await releaseLock(); examState.attemptId = 0; window.alert(error.message); }
            else { $("#exam-save-status").textContent = "We could not confirm your submission yet. Your answers are still here. Check your connection and submit again."; examState.busy = false; }
        } finally {
            examState.submitting = false;
            if (!$("#assessment-exam").hidden) examState.busy = false;
            const confirm = $("#exam-confirm-submit"); if (confirm) confirm.disabled = false;
        }
    }
    function requestExamSubmit() {
        const total = examState.questions.length;
        let answered = 0, flagged = 0;
        examState.questions.forEach(q => { const a = examState.answers[q.question_id]; if (a?.answer !== undefined && a.answer !== null && a.answer !== "" && (!Array.isArray(a.answer) || a.answer.length)) answered++; if (a?.flagged) flagged++; });
        $("#exam-submit-summary").textContent = `${answered} answered, ${total - answered} unanswered, ${flagged} flagged for review.`;
        $("#exam-confirm").hidden = false;
    }

    document.addEventListener("click", async event => {
        const itemButton = event.target.closest("[data-item-key]");
        if (itemButton) { const item = state.items.find(row => row.stable_key === itemButton.dataset.itemKey); if (item) await chooseItem(item); }
        const startAssessment = event.target.closest("[data-start-assessment]");
        if (startAssessment) {
            const key = startAssessment.dataset.startAssessment;
            await openAssessmentDetails(key, true);
        }
        const examQuestionNav = event.target.closest("[data-exam-index]"); if (examQuestionNav) { examState.index = Number(examQuestionNav.dataset.examIndex); renderExam(); }
        if (event.target.closest("#exam-previous")) { examState.index = Math.max(0, examState.index - 1); renderExam(); }
        if (event.target.closest("#exam-next")) { examState.index = Math.min(examState.questions.length - 1, examState.index + 1); renderExam(); }
        if (event.target.closest("#exam-flag")) { const q = examState.questions[examState.index]; if (q) { examState.answers[q.question_id] = { ...(examState.answers[q.question_id] || {}), flagged: !examState.answers[q.question_id]?.flagged }; saveExamAnswer(q.question_id, examState.answers[q.question_id].answer ?? null, examState.answers[q.question_id].flagged); renderExam(); } }
        if (event.target.closest("#exam-submit")) requestExamSubmit();
        if (event.target.closest("#exam-close") && !examState.attemptId) hideExam();
        if (event.target.closest("#exam-results-close")) { hideExam(); if (state.active) await chooseItem(state.active, false); }
        if (event.target.closest("#exam-retry-button")) {
            if (examState.assessmentKey && examState.settings) await startExam(examState.assessmentKey, null, examState.settings);
        }
        if (event.target.closest("#exam-confirm-submit")) {
            const button = $("#exam-confirm-submit"); if (button.disabled || examState.submitting) return;
            button.disabled = true; examState.busy = true;
            const saved = await flushExamAnswers();
            if (!saved) {
                button.disabled = false; examState.busy = false;
                $("#exam-save-status").textContent = "Some answers are still syncing. Check your connection and try submitting again.";
                return;
            }
            $("#exam-confirm").hidden = true;
            await completeExam({ reason: "manual", message: "Assessment submitted." });
        }
        if (event.target.closest("#exam-cancel-submit")) $("#exam-confirm").hidden = true;
        if (event.target.closest("#exam-return-fullscreen")) { try { if (!document.fullscreenElement) await document.documentElement.requestFullscreen(); $("#exam-blocker").hidden = true; restoreExamCapture(); } catch { $("#exam-save-status").textContent = "Fullscreen could not be restored."; } }
        if (event.target.closest("#exam-report-problem")) {
            if (examState.attemptId && window.confirm("Send a technical problem report to the project reviewer?")) {
                const note = window.prompt("Describe the problem (up to 2,000 characters):");
                if (note) { const response = await fetch("../api/assessment-technical-report.php", { method: "POST", credentials: "same-origin", headers: { "Content-Type": "application/json", Accept: "application/json" }, body: JSON.stringify({ attempt_id: examState.attemptId, project_id: Number(projectId), details: note.slice(0, 2000) }) }); const result = await response.json().catch(() => ({})); window.alert(result.message || (response.ok ? "Report sent." : "Could not send report.")); }
            }
        }
        if (event.target.closest("#mark-complete")) await completeCurrent();
        if (event.target.closest("#next-item")) await nextItem();
        if (event.target.closest("#outline-toggle") || event.target.closest("#mobile-outline-open")) outlineDrawer(true);
        if (event.target.closest("#outline-close") || event.target.closest("#workspace-overlay")) outlineDrawer(false);
        const tool = event.target.closest("[data-tool-tab]"); if (tool) { state.tool = tool.dataset.toolTab; renderTools(); }
        const edit = event.target.closest("[data-edit-note]"); if (edit) {
            const note = state.notes.find(row => Number(row.id) === Number(edit.dataset.editNote));
            if (note) { $("#learning-note-text").value = note.body; $("#learning-note-time").value = note.video_timestamp_seconds ?? ""; $("#learning-note-form").dataset.editId = note.id; $("#learning-note-text").focus(); }
        }
        const del = event.target.closest("[data-delete-note]"); if (del) await deleteNote(del.dataset.deleteNote);
        const copy = event.target.closest("[data-copy-content]"); if (copy) {
            const code = $("#item-content pre code")?.textContent || "";
            try { await navigator.clipboard.writeText(code); copy.textContent = "Copied"; } catch { copy.textContent = "Copy unavailable"; }
        }
        if (event.target.closest("[data-feedback]")) $("#learning-save-status").textContent = "Thanks for sharing feedback.";
    });
    document.addEventListener("input", event => { if (event.target.closest("#exam-question")) saveCurrentAnswer(); });
    window.addEventListener("online", () => { if (examState.attemptId) flushExamAnswers(); });
    document.addEventListener("submit", event => {
        if (event.target.id === "learning-note-form") saveNote(event);
        if (event.target.id === "assignment-submit-form") submitAssignment(event);
    });
    window.addEventListener("popstate", async event => {
        const key = event.state?.item || new URLSearchParams(location.search).get("item");
        const item = state.items.find(row => row.stable_key === key && !row.locked);
        if (item) await chooseItem(item, false);
        else if (state.items.length) await chooseItem(state.items.find(row => !row.locked), false);
    });
    window.addEventListener("resize", () => { if (innerWidth > 760) outlineDrawer(false); });
    loadWorkspace();
})();
