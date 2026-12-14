// How a role name reads on screen. super_admin runs everything; admin is an
// Office Admin, confined to the office on their own account.
const LABELS = { super_admin: 'Super Admin', admin: 'Office Admin', user: 'User' };

export const CORE_ROLES = Object.keys(LABELS);

export function roleLabel(name) {
    if (!name) return '';
    return LABELS[name] ?? name.replace(/_/g, ' ').replace(/\b\w/g, c => c.toUpperCase());
}
