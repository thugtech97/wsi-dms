import { useState } from 'react';
import { useForm } from '@inertiajs/react';
import { useConfirm } from '@/Components/Dms/ConfirmDialog';

// Settings → Document Types tab. Lives on the Settings page, so no layout of its own.
// Each type has a code for the {TYPE} part of a document number (MEMO), and
// says whether that number is locked (Immutable) or may be typed over (Override).
// An Office Admin (officeLocked) adds types to their own office only; `folders`
// then holds just that office, and the server files them there regardless.
export default function DocumentTypesPanel({ documentTypes, folders, officeLocked = false }) {
    const [editing, setEditing] = useState(null);
    const { confirm, dialog } = useConfirm();

    const ownOffice  = officeLocked && folders[0] ? String(folders[0].id) : '';
    const createForm = useForm({ name: '', code: '', folder_id: ownOffice, allow_override: false });
    const editForm   = useForm({ name: '', code: '', folder_id: '', allow_override: false });
    const deleteForm = useForm({});

    function handleCreate(e) {
        e.preventDefault();
        createForm.post(route('document-types.store'), {
            onSuccess: () => createForm.reset(),
            preserveState: true, preserveScroll: true,
        });
    }

    function startEdit(type) {
        setEditing(type.id);
        editForm.setData({
            name:           type.name,
            code:           type.code ?? '',
            folder_id:      type.folder_id ? String(type.folder_id) : '',
            allow_override: Boolean(type.allow_override),
        });
    }

    function handleEdit(e, id) {
        e.preventDefault();
        editForm.put(route('document-types.update', id), {
            onSuccess: () => setEditing(null),
            preserveState: true, preserveScroll: true,
        });
    }

    async function handleDelete(id) {
        const ok = await confirm({
            title: 'Delete this document type?',
            message: 'Documents using it will also be removed.',
            confirmLabel: 'Delete type',
            tone: 'danger',
        });
        if (!ok) return;

        deleteForm.delete(route('document-types.destroy', id), { preserveState: true, preserveScroll: true });
    }

    return (
        <>
            <div>

                {/* Create */}
                <Card title="Add Document Type">
                    <form onSubmit={handleCreate}>
                        <div style={{ display: 'flex', gap: '0.75rem', alignItems: 'flex-end', flexWrap: 'wrap' }}>
                            <div style={{ flex: 1, minWidth: 180 }}>
                                <label style={labelSt}>Type Name</label>
                                <input
                                    type="text"
                                    value={createForm.data.name}
                                    onChange={e => createForm.setData('name', e.target.value)}
                                    placeholder="e.g. Memorandum"
                                    style={inputSt}
                                    required
                                />
                                {createForm.errors.name && <Err>{createForm.errors.name}</Err>}
                            </div>
                            <div style={{ width: 120 }}>
                                <label style={labelSt}>Code</label>
                                <input
                                    type="text"
                                    value={createForm.data.code}
                                    onChange={e => createForm.setData('code', e.target.value.toUpperCase())}
                                    placeholder="e.g. MEMO"
                                    maxLength={20}
                                    style={inputSt}
                                />
                                {createForm.errors.code && <Err>{createForm.errors.code}</Err>}
                            </div>
                            <div style={{ minWidth: 180 }}>
                                <label style={labelSt}>{officeLocked ? 'Office' : 'Office (optional)'}</label>
                                <select
                                    value={createForm.data.folder_id}
                                    onChange={e => createForm.setData('folder_id', e.target.value)}
                                    style={inputSt}
                                    disabled={officeLocked}
                                >
                                    {!officeLocked && <option value="">No office</option>}
                                    {folders.map(f => (
                                        <option key={f.id} value={String(f.id)}>{f.name}</option>
                                    ))}
                                </select>
                                {createForm.errors.folder_id && <Err>{createForm.errors.folder_id}</Err>}
                            </div>
                            <div style={{ minWidth: 150 }}>
                                <label style={labelSt}>Document Number</label>
                                <OverrideSelect value={createForm.data.allow_override} onChange={v => createForm.setData('allow_override', v)} />
                            </div>
                            <IndigoBtn type="submit" disabled={createForm.processing}>
                                {createForm.processing ? 'Adding...' : 'Add Type'}
                            </IndigoBtn>
                        </div>
                        <p style={{ fontSize: '0.72rem', color: '#94a3b8', margin: '0.6rem 0 0' }}>
                            The code fills <code>{'{TYPE}'}</code> in the numbering format; left blank it is made from the name (Memo → MEMO).
                            Immutable keeps the generated number; Override lets the person adding the document change it.
                        </p>
                    </form>
                </Card>

                {/* List */}
                <Card title={`${documentTypes.length} Type${documentTypes.length !== 1 ? 's' : ''}`}>
                    {documentTypes.length === 0 ? (
                        <p style={{ color: '#94a3b8', fontSize: '0.85rem' }}>No document types yet.</p>
                    ) : (
                        <table style={{ width: '100%', borderCollapse: 'collapse' }}>
                            <thead>
                                <tr>
                                    {['Name', 'Code', 'Office', 'Number', 'Documents', 'Actions'].map(h => (
                                        <th key={h} style={thSt}>{h}</th>
                                    ))}
                                </tr>
                            </thead>
                            <tbody>
                                {documentTypes.map(type => (
                                    <tr key={type.id}
                                        onMouseEnter={e => e.currentTarget.style.background = '#fafafa'}
                                        onMouseLeave={e => e.currentTarget.style.background = ''}>
                                        <td style={tdSt}>
                                            {editing === type.id ? (
                                                <form onSubmit={e => handleEdit(e, type.id)} style={{ display: 'flex', gap: 8, alignItems: 'center', flexWrap: 'wrap' }}>
                                                    <input
                                                        autoFocus
                                                        value={editForm.data.name}
                                                        onChange={e => editForm.setData('name', e.target.value)}
                                                        style={{ ...inputSt, margin: 0, minWidth: 140 }}
                                                    />
                                                    <input
                                                        value={editForm.data.code}
                                                        onChange={e => editForm.setData('code', e.target.value.toUpperCase())}
                                                        placeholder="Code"
                                                        maxLength={20}
                                                        style={{ ...inputSt, margin: 0, width: 100 }}
                                                    />
                                                    <select
                                                        value={editForm.data.folder_id}
                                                        onChange={e => editForm.setData('folder_id', e.target.value)}
                                                        style={{ ...inputSt, margin: 0, minWidth: 140 }}
                                                        disabled={officeLocked}
                                                    >
                                                        {!officeLocked && <option value="">No office</option>}
                                                        {folders.map(f => (
                                                            <option key={f.id} value={String(f.id)}>{f.name}</option>
                                                        ))}
                                                    </select>
                                                    <OverrideSelect value={editForm.data.allow_override} onChange={v => editForm.setData('allow_override', v)} style={{ margin: 0, width: 130 }} />
                                                    <IndigoBtn type="submit" small disabled={editForm.processing}>Save</IndigoBtn>
                                                    <GhostBtn type="button" onClick={() => setEditing(null)}>Cancel</GhostBtn>
                                                    {(editForm.errors.name || editForm.errors.code) && (
                                                        <div style={{ width: '100%' }}><Err>{editForm.errors.name || editForm.errors.code}</Err></div>
                                                    )}
                                                </form>
                                            ) : (
                                                <span style={{ fontWeight: 500, color: '#0f172a' }}>{type.name}</span>
                                            )}
                                        </td>
                                        <td style={tdSt}>
                                            <span style={{ fontFamily: 'monospace', fontWeight: 700, color: '#334155' }}>{type.number_code || '—'}</span>
                                        </td>
                                        <td style={tdSt}>
                                            {type.folder_name ? (
                                                <span style={{ fontSize: '0.78rem', background: '#eef2ff', color: '#4f46e5', border: '1px solid #c7d2fe', borderRadius: 4, padding: '0.15rem 0.5rem', fontWeight: 500 }}>
                                                    {type.folder_name}
                                                </span>
                                            ) : (
                                                <span style={{ fontSize: '0.78rem', color: '#cbd5e1' }}>—</span>
                                            )}
                                        </td>
                                        <td style={tdSt}>
                                            {type.allow_override
                                                ? <span style={{ fontSize: '0.75rem', background: '#fffbeb', color: '#b45309', border: '1px solid #fde68a', borderRadius: 4, padding: '0.15rem 0.5rem', fontWeight: 600 }}>Override</span>
                                                : <span style={{ fontSize: '0.75rem', background: '#f1f5f9', color: '#475569', border: '1px solid #e2e8f0', borderRadius: 4, padding: '0.15rem 0.5rem', fontWeight: 600 }}>Immutable</span>}
                                        </td>
                                        <td style={tdSt}>
                                            <span style={{ fontSize: '0.8rem', color: '#64748b' }}>{type.documents_count ?? 0} docs</span>
                                        </td>
                                        <td style={tdSt}>
                                            {editing !== type.id && (
                                                <div style={{ display: 'flex', gap: 8 }}>
                                                    <GhostBtn onClick={() => startEdit(type)}>Edit</GhostBtn>
                                                    <DangerBtn onClick={() => handleDelete(type.id)}>Delete</DangerBtn>
                                                </div>
                                            )}
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    )}
                </Card>
            </div>
            {dialog}
        </>
    );
}

const labelSt = { fontWeight: 500, fontSize: '0.8rem', color: '#64748b', display: 'block', marginBottom: '0.35rem' };
const inputSt  = { width: '100%', padding: '0.47rem 0.75rem', fontSize: '0.85rem', border: '1px solid #cbd5e1', borderRadius: 6, color: '#1e293b', outline: 'none', boxSizing: 'border-box' };
const thSt     = { fontWeight: 600, textTransform: 'uppercase', fontSize: '0.7rem', letterSpacing: '0.5px', color: '#64748b', padding: '0.75rem 1rem', borderBottom: '2px solid #f1f5f9', background: '#f8fafc', textAlign: 'left' };
const tdSt     = { padding: '0.85rem 1rem', borderBottom: '1px solid #f1f5f9', fontSize: '0.85rem', color: '#334155' };

function Card({ title, children }) {
    return (
        <div style={{ background: '#fff', border: '1px solid #e2e8f0', borderRadius: 8, boxShadow: '0 1px 3px rgba(0,0,0,0.05)', marginBottom: '1.5rem' }}>
            <div style={{ padding: '0.85rem 1.25rem', borderBottom: '1px solid #f1f5f9', fontWeight: 600, color: '#1e293b', fontSize: '0.875rem' }}>{title}</div>
            <div style={{ padding: '1.25rem' }}>{children}</div>
        </div>
    );
}
/** Immutable: the generated number stands. Override: the user may type over it. */
function OverrideSelect({ value, onChange, style }) {
    return (
        <select value={value ? '1' : '0'} onChange={e => onChange(e.target.value === '1')} style={{ ...inputSt, ...style }}>
            <option value="0">Immutable</option>
            <option value="1">Override</option>
        </select>
    );
}
function Err({ children }) {
    return <p style={{ color: '#ef4444', fontSize: '0.75rem', marginTop: 4 }}>{children}</p>;
}
function IndigoBtn({ children, small, ...props }) {
    return (
        <button {...props} style={{ padding: small ? '0.35rem 0.75rem' : '0.5rem 1rem', background: props.disabled ? '#a5b4fc' : '#6366f1', color: '#fff', fontWeight: 500, fontSize: '0.85rem', borderRadius: 6, border: 'none', cursor: props.disabled ? 'not-allowed' : 'pointer', whiteSpace: 'nowrap' }}>
            {children}
        </button>
    );
}
function GhostBtn({ children, ...props }) {
    return (
        <button {...props} style={{ padding: '0.35rem 0.75rem', fontSize: '0.8rem', border: '1px solid #e2e8f0', borderRadius: 6, background: '#fff', color: '#64748b', cursor: 'pointer' }}>
            {children}
        </button>
    );
}
function DangerBtn({ children, ...props }) {
    return (
        <button {...props} style={{ padding: '0.35rem 0.75rem', fontSize: '0.8rem', border: '1px solid #fecaca', borderRadius: 6, background: '#fff5f5', color: '#dc2626', cursor: 'pointer' }}>
            {children}
        </button>
    );
}
