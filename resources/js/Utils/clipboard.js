/**
 * Copy text to clipboard with a textarea fallback for non-HTTPS contexts.
 * Returns a promise that resolves when the copy succeeds (or the fallback
 * textarea is created — document.execCommand is best-effort).
 */
export async function copyToClipboard(text) {
    try {
        await navigator.clipboard.writeText(text);
    } catch {
        const ta = document.createElement("textarea");
        ta.value = text;
        ta.style.cssText = "position:fixed;left:-9999px";
        document.body.appendChild(ta);
        ta.focus();
        ta.select();
        document.execCommand("copy");
        document.body.removeChild(ta);
    }
}
