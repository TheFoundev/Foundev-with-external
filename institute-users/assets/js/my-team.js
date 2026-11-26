// =========================================================
// FOUNDEV — MY TEAM
// File: institute-users/assets/js/my-team.js
// =========================================================

"use strict";

const TEAM_CONFIG = {
    dashboardApi: "../api/student/dashboard.php",
    teamApi: "../api/student/team.php",
    logoutApi: "../api/student/logout.php",
    homePage: "../../index.html"
};

let teamMembers = [];
let teamInvitations = [];
let currentTeam = null;
let selectedStudent = null;
let currentStudentId = null;

// ---------------------------------------------------------
// INITIALIZE
// ---------------------------------------------------------

document.addEventListener("DOMContentLoaded", () => {
    initializeSidebar();
    initializeWorkspaceSearch();
    initializeProfile();
    initializeLogout();
    initializeTeamModals();
    initializeMemberFilters();
    initializeTeamPage();
});

// ---------------------------------------------------------
// 1. MOBILE SIDEBAR
// ---------------------------------------------------------

function initializeSidebar() {
    const sidebar = document.getElementById("sidebar");
    const button = document.getElementById("mobile-menu");
    const overlay = document.getElementById("sidebar-overlay");

    if (!sidebar || !button || !overlay) return;

    function closeSidebar() {
        sidebar.classList.remove("open");
        overlay.classList.remove("visible");

        button.setAttribute("aria-expanded", "false");
        button.setAttribute("aria-label", "Open navigation");

        document.body.style.overflow = "";
    }

    button.addEventListener("click", () => {
        const isOpen = !sidebar.classList.contains("open");

        sidebar.classList.toggle("open", isOpen);
        overlay.classList.toggle("visible", isOpen);

        button.setAttribute("aria-expanded", String(isOpen));
        button.setAttribute(
            "aria-label",
            isOpen ? "Close navigation" : "Open navigation"
        );

        document.body.style.overflow = isOpen ? "hidden" : "";
    });

    overlay.addEventListener("click", closeSidebar);

    sidebar.querySelectorAll(".nav-link").forEach(link => {
        link.addEventListener("click", closeSidebar);
    });

    document.addEventListener("keydown", event => {
        if (event.key === "Escape") {
            closeSidebar();
            closeAllModals();
        }
    });

    window.addEventListener("resize", () => {
        if (window.innerWidth > 700) {
            closeSidebar();
        }
    });
}

// ---------------------------------------------------------
// 2. WORKSPACE SEARCH
// ---------------------------------------------------------

function initializeWorkspaceSearch() {
    const form = document.getElementById("workspace-search");
    const input = document.getElementById("workspace-search-input");

    if (!form || !input) return;

    document.addEventListener("keydown", event => {
        const target = event.target;

        const isTyping =
            target instanceof HTMLInputElement ||
            target instanceof HTMLTextAreaElement ||
            target instanceof HTMLSelectElement ||
            target?.isContentEditable;

        if (
            event.key === "/" &&
            !isTyping &&
            !event.ctrlKey &&
            !event.metaKey &&
            !event.altKey
        ) {
            event.preventDefault();
            input.focus();
        }

        if (event.key === "Escape" && document.activeElement === input) {
            input.value = "";
            input.blur();
        }
    });

    form.addEventListener("submit", event => {
        event.preventDefault();

        const query = input.value.trim();

        if (!query) {
            input.focus();
            return;
        }

        const destination = new URL(
            "explore-projects.html",
            window.location.href
        );

        destination.searchParams.set("q", query);

        window.location.href = destination.href;
    });
}

// ---------------------------------------------------------
// 3. STUDENT PROFILE
// ---------------------------------------------------------

async function initializeProfile() {
    try {
        const response = await fetch(TEAM_CONFIG.dashboardApi, {
            method: "GET",
            credentials: "same-origin",
            headers: {
                Accept: "application/json"
            },
            cache: "no-store"
        });

        if (response.status === 401 || response.status === 403) {
            window.location.replace(TEAM_CONFIG.homePage);
            return;
        }

        if (!response.ok) {
            throw new Error("Unable to load your student profile.");
        }

        const data = await response.json();

        if (!data || data.success !== true) {
            throw new Error(
                data?.message || "Unable to load your student profile."
            );
        }

        const student = data.student || {};
        const name = safeText(student.name, "Student");

        setText("student-name", name);

        setText(
            "student-institution",
            safeText(student.institution_name, "Student account")
        );

        setText("student-avatar", getInitials(name));

        const stats = data.stats || {};
        const notificationDot = document.getElementById("notification-dot");

        if (notificationDot) {
            notificationDot.hidden =
                !(Number(stats.unread_notifications) > 0);
        }
    } catch (error) {
        console.error("[Foundev My Team] Profile loading:", error);
    }
}

// ---------------------------------------------------------
// 4. TEAM PAGE AND BACKEND DATA
// ---------------------------------------------------------

async function initializeTeamPage() {
    try {
        const data = await teamApiRequest("GET");

currentStudentId = Number(data.student?.id || 0);

currentTeam = data.team || null;

        teamMembers = Array.isArray(data.members)
            ? data.members.map(member => ({
                ...member,
                name: member.full_name,
                role: member.member_role,
                email: member.username
                    ? "@" + member.username
                    : "Username unavailable"
            }))
            : [];

        teamInvitations = Array.isArray(data.incoming_invitations)
            ? data.incoming_invitations.map(invitation => ({
                ...invitation,
                name: invitation.inviter_name,
                status: "pending",
                created_at: invitation.created_at
            }))
            : [];

        updateTeamSummary();
        renderMembers();
        renderInvitations();

        const createButton = document.getElementById("create-team-button");
        const emptyCreateButton = document.getElementById("empty-create-team-button");
        const inviteButton = document.getElementById("invite-member-button");

        const isLeader = currentTeam &&
            Number(currentTeam.leader_student_id) > 0 &&
            Number(currentTeam.leader_student_id) === Number(data.student.id);

        if (createButton) {
            createButton.hidden = !!currentTeam;
        }

        if (emptyCreateButton) {
            emptyCreateButton.hidden = !!currentTeam;
        }

        if (inviteButton) {
            inviteButton.hidden = !isLeader ||
                Number(currentTeam.member_count) >= 3;
        }

    } catch (error) {
        console.error("[Foundev My Team] Team loading:", error);
        window.alert(error.message || "Unable to load your team.");
    }
}
// ---------------------------------------------------------
// TEAM API HELPER
// ---------------------------------------------------------

async function teamApiRequest(method = "GET", payload = null) {
    const options = {
        method,
        credentials: "same-origin",
        headers: {
            Accept: "application/json"
        },
        cache: "no-store"
    };

    if (payload) {
        options.headers["Content-Type"] = "application/json";
        options.body = JSON.stringify(payload);
    }

    const response = await fetch(TEAM_CONFIG.teamApi, options);

    const data = await response.json().catch(() => null);

    if (!response.ok || !data || data.success !== true) {
        throw new Error(
            data?.message || "The team request could not be completed."
        );
    }

    return data;
}
// ---------------------------------------------------------
// 5. TEAM SUMMARY
// ---------------------------------------------------------

function updateTeamSummary() {
    const teamName = currentTeam
        ? safeText(currentTeam.team_name, "Unnamed team")
        : "Not in a team yet";

    const caption = currentTeam
        ? "Your team, working towards something meaningful."
        : "Your next collaboration starts here.";

    setText("summary-team-name", teamName);
    setText("summary-team-caption", caption);
    setText("summary-member-count", teamMembers.length);

    setText(
        "summary-pending-count",
        teamInvitations.length
    );
}

// ---------------------------------------------------------
// 6. MEMBER SEARCH AND ROLE FILTER
// ---------------------------------------------------------

function initializeMemberFilters() {
    const searchInput = document.getElementById("member-search");
    const roleFilter = document.getElementById("role-filter");

    if (searchInput) {
        searchInput.addEventListener("input", renderMembers);
    }

    if (roleFilter) {
        roleFilter.addEventListener("change", renderMembers);
    }
}


function renderMembers() {
    const container = document.getElementById("team-member-list");

    if (!container) return;

    const searchInput = document.getElementById("member-search");
    const roleFilter = document.getElementById("role-filter");

    const query = safeText(searchInput?.value, "").toLowerCase();
    const selectedRole = roleFilter?.value || "all";

    const isLeader = currentTeam &&
        Number(currentTeam.leader_student_id) === currentStudentId;

    const filteredMembers = teamMembers.filter(member => {
        const name = safeText(member.name, "").toLowerCase();
        const email = safeText(member.email, "").toLowerCase();
        const role = normalizeRole(member.role);

        const matchesSearch =
            name.includes(query) || email.includes(query);

        const matchesRole =
            selectedRole === "all" || selectedRole === role;

        return matchesSearch && matchesRole;
    });

    container.replaceChildren();

    if (filteredMembers.length === 0) {
        renderMemberEmptyState(container);
        return;
    }

    filteredMembers.forEach((member, index) => {
        const row = document.createElement("article");

        row.className = "team-member-row";
        row.style.animationDelay = `${index * 45}ms`;

        const nameText = safeText(member.name, "Team member");
        const emailText = safeText(member.email, "Username unavailable");
        const role = normalizeRole(member.role);

        const avatar = document.createElement("span");
        avatar.className = "member-avatar";
        avatar.textContent = getInitials(nameText);
        avatar.setAttribute("aria-hidden", "true");

        const details = document.createElement("div");
        details.className = "member-details";

        const name = document.createElement("strong");
        name.textContent = nameText;

        const email = document.createElement("small");
        email.textContent = emailText;

        details.append(name, email);

        const roleBadge = document.createElement("span");
        roleBadge.className = "member-role";

        if (role === "leader") {
            roleBadge.classList.add("leader");
            roleBadge.textContent = "Team leader";
        } else {
            roleBadge.textContent = "Member";
        }

        row.append(avatar, details, roleBadge);

        // Only the Team Leader can remove regular members.
        if (isLeader && role !== "leader") {
            const removeButton = document.createElement("button");

            removeButton.type = "button";
            removeButton.className = "remove-member-button";
            removeButton.textContent = "Remove";

            removeButton.addEventListener("click", () => {
                removeTeamMember(member.id, nameText);
            });

            row.appendChild(removeButton);
        }

        container.appendChild(row);
    });
}

async function removeTeamMember(studentId, studentName) {
    if (!studentId) {
        window.alert("Invalid team member.");
        return;
    }

    const confirmed = window.confirm(
        `Are you sure you want to remove ${studentName} from your team?`
    );

    if (!confirmed) return;

    try {
        await teamApiRequest("POST", {
            action: "remove_member",
            student_id: Number(studentId)
        });

        window.alert(`${studentName} has been removed from your team.`);

        await initializeTeamPage();

    } catch (error) {
        console.error("[Foundev Remove Member]", error);

        window.alert(
            error.message || "Unable to remove this team member."
        );
    }
}


function renderMemberEmptyState(container) {
    const empty = document.createElement("div");
    empty.className = "team-empty-state";

    const illustration = document.createElement("div");
    illustration.className = "empty-illustration";
    illustration.setAttribute("aria-hidden", "true");

    const symbol = document.createElement("span");
    symbol.textContent = teamMembers.length ? "⌕" : "＋";

    illustration.appendChild(symbol);

    const eyebrow = document.createElement("p");
    eyebrow.className = "eyebrow";

    const heading = document.createElement("h3");
    const description = document.createElement("p");

    if (teamMembers.length > 0) {
        eyebrow.textContent = "NO MATCHES FOUND";
        heading.textContent = "No members match your search.";
        description.textContent =
            "Try another name, email address, or role filter.";
    } else {
        eyebrow.textContent = "EVERY GREAT IDEA STARTS SOMEWHERE";
        heading.textContent = "Your team story starts here.";
        description.textContent =
            "Create a team to bring collaborators together, or wait for an invitation to join an existing team.";
    }

    empty.append(illustration, eyebrow, heading, description);

    if (teamMembers.length === 0) {
        const createButton = document.createElement("button");

        createButton.className = "team-primary-button";
        createButton.type = "button";
        createButton.textContent = "Create your first team ↗";

        createButton.addEventListener("click", () => {
            openModal("team");
        });

        empty.appendChild(createButton);
    }

    container.appendChild(empty);
}

// ---------------------------------------------------------
// 7. INVITATIONS
// ---------------------------------------------------------

function renderInvitations() {
    const container = document.getElementById("invitation-list");

    if (!container) return;

    setText("invitation-count", `${teamInvitations.length} pending`);
    setText("summary-pending-count", teamInvitations.length);

    container.replaceChildren();

    if (teamInvitations.length === 0) {
        const empty = document.createElement("div");
        empty.className = "invitation-empty";

        const mark = document.createElement("span");
        mark.className = "invitation-empty-mark";
        mark.textContent = "↗";

        const content = document.createElement("div");

        const heading = document.createElement("strong");
        heading.textContent = "No pending invitations";

        const description = document.createElement("p");
        description.textContent =
            "Team invitations will appear here when available.";

        content.append(heading, description);
        empty.append(mark, content);
        container.appendChild(empty);

        return;
    }

    teamInvitations.forEach(invitation => {
        const row = document.createElement("div");
        row.className = "invitation-row";

        const person = document.createElement("div");
        person.className = "invitation-person";

        const name = document.createElement("strong");
        name.textContent =
            safeText(invitation.inviter_name, "Student");

        const teamName = document.createElement("small");
        teamName.textContent =
            `Invited you to ${safeText(invitation.team_name, "a team")}`;

        person.append(name, teamName);

        const actions = document.createElement("div");
        actions.className = "invitation-actions";

        const accept = document.createElement("button");
        accept.type = "button";
        accept.className = "team-primary-button";
        accept.textContent = "Accept";

        accept.addEventListener("click", () => {
            respondToInvitation(invitation.id, "accept");
        });

        const decline = document.createElement("button");
        decline.type = "button";
        decline.className = "team-secondary-button";
        decline.textContent = "Decline";

        decline.addEventListener("click", () => {
            respondToInvitation(invitation.id, "decline");
        });

        actions.append(accept, decline);
        row.append(person, actions);
        container.appendChild(row);
    });
}
// ---------------------------------------------------------
// RESPOND TO TEAM INVITATION
// ---------------------------------------------------------

async function respondToInvitation(invitationId, decision) {
    try {
        await teamApiRequest("POST", {
            action: "respond_invitation",
            invitation_id: invitationId,
            decision
        });

        await initializeTeamPage();

        window.alert(
            decision === "accept"
                ? "You have joined the team."
                : "Invitation declined."
        );

    } catch (error) {
        window.alert(error.message);
    }
}
// ---------------------------------------------------------
// 8. CREATE TEAM AND INVITE MEMBER MODALS
// ---------------------------------------------------------

function initializeTeamModals() {
    document.getElementById("create-team-button")
        ?.addEventListener("click", () => openModal("team"));

    document.getElementById("empty-create-team-button")
        ?.addEventListener("click", () => openModal("team"));

    document.getElementById("invite-member-button")
        ?.addEventListener("click", () => openModal("invite"));

    document.querySelectorAll("[data-close-modal]").forEach(button => {
        button.addEventListener("click", closeAllModals);
    });

    document.querySelectorAll(".team-modal-backdrop").forEach(backdrop => {
        backdrop.addEventListener("click", event => {
            if (event.target === backdrop) {
                closeAllModals();
            }
        });
    });

    document.getElementById("create-team-form")
        ?.addEventListener("submit", handleCreateTeamSubmit);

    document.getElementById("invite-member-form")
        ?.addEventListener("submit", handleInviteSubmit);
        document.getElementById("send-student-invitation")
    ?.addEventListener("click", sendStudentInvitation);

document.getElementById("invite-username-input")
    ?.addEventListener("input", clearStudentPreview);
}

function openModal(type) {
    const modalId = type === "team"
        ? "team-modal-backdrop"
        : "invite-modal-backdrop";

    const modal = document.getElementById(modalId);

    if (!modal) return;

    closeAllModals();

    modal.hidden = false;
    document.body.style.overflow = "hidden";

    const input = modal.querySelector("input");

    window.setTimeout(() => {
        input?.focus();
    }, 30);
}

function closeAllModals() {
    document.querySelectorAll(".team-modal-backdrop").forEach(modal => {
        modal.hidden = true;
    });

    document.body.style.overflow = "";
}

// ---------------------------------------------------------
// 9. CREATE TEAM FORM
// ---------------------------------------------------------

async function handleCreateTeamSubmit(event) {
    event.preventDefault();

    const input = document.getElementById("team-name-input");
    const message = document.getElementById("create-team-message");
    const submitButton = event.currentTarget.querySelector(
        'button[type="submit"]'
    );

    if (!input || !message) return;

    const teamName = input.value.trim();

    message.className = "form-message";
    message.textContent = "";

    if (teamName.length < 2 || teamName.length > 80) {
        message.classList.add("error");
        message.textContent = "Team name must contain 2–80 characters.";
        return;
    }

    try {
        if (submitButton) submitButton.disabled = true;

        message.textContent = "Creating your team...";

        await teamApiRequest("POST", {
            action: "create_team",
            team_name: teamName
        });

        message.classList.remove("error");
        message.textContent = "Your team has been created.";

        input.value = "";

        await initializeTeamPage();

        setTimeout(closeAllModals, 700);

    } catch (error) {
        message.classList.add("error");
        message.textContent = error.message;

    } finally {
        if (submitButton) submitButton.disabled = false;
    }
}

// ---------------------------------------------------------
// 10. INVITE MEMBER FORM
// ---------------------------------------------------------


// ---------------------------------------------------------
// 10. SEARCH STUDENT AND SHOW PROFILE
// ---------------------------------------------------------

async function handleInviteSubmit(event) {
    event.preventDefault();

    const input = document.getElementById("invite-username-input");
    const message = document.getElementById("invite-member-message");
    const findButton = document.getElementById("find-student-button");
    const preview = document.getElementById("student-preview-card");

    if (!input || !message || !preview) return;

    const username = input.value.trim();

    clearStudentPreview();

    message.className = "form-message";
    message.textContent = "";

    if (!username) {
        message.classList.add("error");
        message.textContent = "Enter a student username.";
        return;
    }

    try {
        if (findButton) findButton.disabled = true;

        message.textContent = "Searching for student...";

        const result = await teamApiRequest("POST", {
            action: "search_student",
            username: username
        });

        if (!result.student || !result.student.id) {
            throw new Error("Student profile could not be loaded.");
        }

        selectedStudent = result.student;

        setText(
            "preview-student-name",
            selectedStudent.full_name || "Foundev Student"
        );

        setText(
            "preview-student-username",
            "@" + selectedStudent.username
        );

        setText(
            "preview-student-avatar",
            getInitials(selectedStudent.full_name || "Student")
        );

        preview.hidden = false;

        const sendButton = document.getElementById(
            "send-student-invitation"
        );

        if (sendButton) {
            sendButton.hidden = false;
        }

        message.textContent = "Student found. Review the profile below.";

    } catch (error) {
        message.classList.add("error");
        message.textContent = error.message;

    } finally {
        if (findButton) findButton.disabled = false;
    }
}


// ---------------------------------------------------------
// CLEAR STUDENT PREVIEW
// ---------------------------------------------------------

function clearStudentPreview() {
    selectedStudent = null;

    const preview = document.getElementById("student-preview-card");
    const sendButton = document.getElementById("send-student-invitation");

    if (preview) preview.hidden = true;
    if (sendButton) sendButton.hidden = true;
}


// ---------------------------------------------------------
// SEND INVITATION AFTER PROFILE CONFIRMATION
// ---------------------------------------------------------

async function sendStudentInvitation() {
    const message = document.getElementById("invite-member-message");
    const sendButton = document.getElementById("send-student-invitation");
    const input = document.getElementById("invite-username-input");

    if (!selectedStudent || !selectedStudent.id) {
        if (message) {
            message.className = "form-message error";
            message.textContent = "Search for a student first.";
        }
        return;
    }

    try {
        if (sendButton) sendButton.disabled = true;

        if (message) {
            message.className = "form-message";
            message.textContent = "Sending invitation...";
        }

        await teamApiRequest("POST", {
            action: "invite_student",
            student_id: selectedStudent.id
        });

        if (message) {
            message.textContent = "Invitation sent successfully.";
        }

        if (input) input.value = "";

        clearStudentPreview();

        await initializeTeamPage();

        window.setTimeout(closeAllModals, 900);

    } catch (error) {
        if (message) {
            message.className = "form-message error";
            message.textContent = error.message;
        }

    } finally {
        if (sendButton) sendButton.disabled = false;
    }
}


// ---------------------------------------------------------
// 11. LOGOUT
// ---------------------------------------------------------

function initializeLogout() {
    const button = document.getElementById("student-logout");

    if (!button) return;

    button.addEventListener("click", async () => {
        const confirmed = window.confirm(
            "Are you sure you want to sign out of Foundev?"
        );

        if (!confirmed) return;

        button.disabled = true;

        const label = button.querySelector("span");

        if (label) {
            label.textContent = "Signing out...";
        }

        try {
            const response = await fetch(TEAM_CONFIG.logoutApi, {
                method: "POST",
                credentials: "same-origin",
                headers: {
                    Accept: "application/json"
                },
                cache: "no-store"
            });

            const data = await response.json().catch(() => null);

            if (!response.ok || !data || data.success !== true) {
                throw new Error(
                    data?.message || "Sign out failed."
                );
            }

            window.location.replace(TEAM_CONFIG.homePage);

        } catch (error) {
            console.error("[Foundev Logout]", error);

            window.alert(
                "We couldn't complete sign out. Please try again."
            );

            button.disabled = false;

            if (label) {
                label.textContent = "Sign out";
            }
        }
    });
}

// ---------------------------------------------------------
// 12. SAFE TEXT HELPERS
// ---------------------------------------------------------

function safeText(value, fallback = "") {
    if (typeof value !== "string" && typeof value !== "number") {
        return fallback;
    }

    const result = String(value).trim();

    return result || fallback;
}

function setText(elementId, value) {
    const element = document.getElementById(elementId);

    if (!element) return;

    element.textContent = String(value ?? "");
}

function getInitials(name) {
    const parts = safeText(name, "Student")
        .split(/\s+/)
        .filter(Boolean);

    if (!parts.length) return "ST";

    return parts
        .slice(0, 2)
        .map(part => part.charAt(0).toUpperCase())
        .join("");
}

function normalizeRole(value) {
    const role = String(value || "").toLowerCase().trim();

    if (["leader", "team leader", "owner"].includes(role)) {
        return "leader";
    }

    return "member";
}

function formatDate(value) {
    if (!value) return "recently";

    const date = new Date(value);

    if (Number.isNaN(date.getTime())) {
        return "recently";
    }

    return date.toLocaleDateString("en-IN", {
        day: "numeric",
        month: "short",
        year: "numeric"
    });
}
