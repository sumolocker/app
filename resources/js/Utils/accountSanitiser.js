const VALID_TYPES = ['assets', 'liabilities', 'equity', 'income', 'expenses'];
const FULL_NAME_RE = /^(assets|liabilities|equity|income|expenses):[a-z0-9-]+(:[a-z0-9-]+)*$/;

export function sanitisePath(input) {
    let s = input.toLowerCase().trim();
    s = s.replace(/\s+/g, '-');
    s = s.replace(/[^a-z0-9:-]/g, '');
    s = s.replace(/:{2,}/g, ':');
    s = s.replace(/^:|:$/g, '');
    return s;
}

export function buildFullName(type, path) {
    const sanitised = sanitisePath(path);
    if (!sanitised) return null;
    const full = `${type}:${sanitised}`;
    return FULL_NAME_RE.test(full) ? full : null;
}

export { VALID_TYPES, FULL_NAME_RE };
