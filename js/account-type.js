"use strict";

(() => {
    const mode = new URLSearchParams(window.location.search).get("mode") === "signup"
        ? "signup"
        : "login";
    const title = document.getElementById("account-type-title");
    const description = document.getElementById("account-type-description");
    const backLink = document.getElementById("account-type-back");
    const signupNote = document.getElementById("institution-signup-note");

    title.textContent = mode === "signup" ? "Who are you joining as?" : "How do you use Foundev?";
    description.textContent = mode === "signup"
        ? "Choose your account type to continue with the right sign-up process."
        : "Choose your account type to open the right sign-in page.";
    backLink.href = mode === "signup" ? "signup.html" : "login.html";

    document.querySelectorAll("[data-account]").forEach(link => {
        const account = link.dataset.account;
        const targets = {
            external: mode === "signup" ? "signup.html" : "login.html",
            "institute-student": mode === "signup"
                ? "institute-student-signup.html"
                : "institute-student-login.html",
            "institute-admin": mode === "signup"
                ? "institute-partnership.html"
                : "institute-admin-login.html"
        };
        link.href = targets[account] || "login.html";
    });

    signupNote.hidden = mode !== "signup";
})();
