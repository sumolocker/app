import { useState, useRef, useEffect } from 'react';
import { Head, Link, router, useForm } from '@inertiajs/react';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import ImportJournalModal from '@/Components/ImportJournalModal';
import ReplaceJournalModal from '@/Components/ReplaceJournalModal';
import Dropdown from '@/Components/Dropdown';

export default function Index({ journalFiles }) {
    const [confirmDelete, setConfirmDelete] = useState(null);
    const [editing, setEditing] = useState(null);
    const [importOpen, setImportOpen] = useState(false);
    const [replacing, setReplacing] = useState(null);
    const [editName, setEditName] = useState('');
    const [editError, setEditError] = useState(null);
    const [editSaving, setEditSaving] = useState(false);
    const editRef = useRef(null);

    const { data, setData, post, processing, errors, reset } = useForm({ name: '' });

    function handleCreate(e) {
        e.preventDefault();
        post(route('journals.store'), { onSuccess: () => reset() });
    }

    function handleDelete(id) {
        router.delete(route('journals.destroy', id), {
            onSuccess: () => setConfirmDelete(null),
        });
    }

    function startRename(jf) {
        setEditing(jf.id);
        setEditName(jf.name);
        setEditError(null);
        setConfirmDelete(null);
    }

    function cancelRename() {
        setEditing(null);
        setEditName('');
        setEditError(null);
    }

    async function submitRename(id) {
        const trimmed = editName.trim();
        if (!trimmed) return;

        setEditSaving(true);
        setEditError(null);

        try {
            const res = await fetch(route('journals.rename', id), {
                method: 'PATCH',
                headers: {
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content ?? '',
                    Accept: 'application/json',
                },
                body: JSON.stringify({ name: trimmed }),
            });

            const json = await res.json();

            if (res.ok && json.ok) {
                cancelRename();
                router.reload({ only: ['journalFiles'] });
            } else {
                setEditError(json.errors?.name?.[0] ?? json.message ?? 'Rename failed.');
            }
        } catch (e) {
            setEditError(e.message);
        } finally {
            setEditSaving(false);
        }
    }

    function handleRenameKeyDown(e, id) {
        if (e.key === 'Enter') {
            e.preventDefault();
            submitRename(id);
        } else if (e.key === 'Escape') {
            cancelRename();
        }
    }

    useEffect(() => {
        if (editing && editRef.current) {
            editRef.current.focus();
            editRef.current.select();
        }
    }, [editing]);

    return (
        <AuthenticatedLayout
            header={
                <h2 className="text-xl font-semibold leading-tight">
                    My Journals
                </h2>
            }
        >
            <Head title="Journals" />

            <div className="py-8">
                <div className="mx-auto max-w-3xl px-4 sm:px-6 lg:px-8">

                    {/* Create form */}
                    <form onSubmit={handleCreate} className="mb-8 flex gap-3">
                        <input
                            type="text"
                            value={data.name}
                            onChange={(e) => setData('name', e.target.value)}
                            placeholder="New journal name…"
                            className="flex-1 rounded-md border border-gray-300 bg-white px-3 py-2 text-sm text-gray-900 placeholder-gray-400 focus:border-indigo-500 focus:outline-none focus:ring-1 focus:ring-indigo-500 dark:border-gray-600 dark:bg-gray-800 dark:text-gray-100 dark:placeholder-gray-500"
                        />
                        <button
                            type="submit"
                            disabled={processing || !data.name.trim()}
                            className="rounded-md bg-indigo-600 px-4 py-2 text-sm font-medium text-white hover:bg-indigo-500 disabled:opacity-50"
                        >
                            Create
                        </button>
                        <button
                            type="button"
                            onClick={() => setImportOpen(true)}
                            className="rounded-md border border-gray-300 px-4 py-2 text-sm font-medium text-gray-700 hover:bg-gray-50 dark:border-gray-600 dark:text-gray-300 dark:hover:bg-gray-700"
                        >
                            Import
                        </button>
                    </form>
                    {errors.name && (
                        <p className="mb-4 text-sm text-red-400">{errors.name}</p>
                    )}

                    {/* Journal list */}
                    {journalFiles.length === 0 ? (
                        <p className="text-sm text-gray-500 dark:text-gray-400">
                            No journals yet. Create one above.
                        </p>
                    ) : (
                        <ul className="divide-y divide-gray-200 rounded-lg border border-gray-200 bg-white dark:divide-gray-700 dark:border-gray-700 dark:bg-gray-800">
                            {journalFiles.map((jf) => (
                                <li key={jf.id} className="px-4 py-3">
                                    <div className="flex items-center justify-between">
                                        {editing === jf.id ? (
                                            <div className="flex flex-1 items-center gap-2 pr-4">
                                                <input
                                                    ref={editRef}
                                                    type="text"
                                                    value={editName}
                                                    onChange={(e) => setEditName(e.target.value)}
                                                    onKeyDown={(e) => handleRenameKeyDown(e, jf.id)}
                                                    disabled={editSaving}
                                                    className="flex-1 rounded border border-gray-300 bg-white px-2 py-1 text-sm text-gray-900 focus:border-indigo-500 focus:outline-none focus:ring-1 focus:ring-indigo-500 dark:border-gray-600 dark:bg-gray-800 dark:text-gray-100"
                                                />
                                                <button
                                                    onClick={() => submitRename(jf.id)}
                                                    disabled={editSaving || !editName.trim()}
                                                    className="text-sm font-medium text-indigo-400 hover:underline disabled:opacity-50"
                                                >
                                                    {editSaving ? 'Saving…' : 'Save'}
                                                </button>
                                                <button
                                                    onClick={cancelRename}
                                                    disabled={editSaving}
                                                    className="text-sm text-gray-400 hover:underline"
                                                >
                                                    Cancel
                                                </button>
                                            </div>
                                        ) : (
                                            <Link
                                                href={route('journals.show', jf.id)}
                                                className="text-sm font-medium text-indigo-400 hover:underline"
                                            >
                                                {jf.name}
                                            </Link>
                                        )}

                                        <div className="flex items-center gap-3">
                                            <StatusDot exitCode={jf.last_validation_exit_code} />

                                            {confirmDelete === jf.id ? (
                                                <span className="flex items-center gap-2 text-sm">
                                                    <span className="text-gray-400">Delete?</span>
                                                    <button
                                                        onClick={() => handleDelete(jf.id)}
                                                        className="font-medium text-red-400 hover:underline"
                                                    >
                                                        Yes
                                                    </button>
                                                    <button
                                                        onClick={() => setConfirmDelete(null)}
                                                        className="font-medium text-gray-400 hover:underline"
                                                    >
                                                        No
                                                    </button>
                                                </span>
                                            ) : editing !== jf.id && (
                                                <Dropdown>
                                                    <Dropdown.Trigger>
                                                        <button className="rounded p-1 text-gray-400 hover:bg-gray-100 hover:text-gray-600 dark:hover:bg-gray-700 dark:hover:text-gray-200">
                                                            <svg className="h-5 w-5" fill="currentColor" viewBox="0 0 20 20">
                                                                <path d="M10 6a2 2 0 110-4 2 2 0 010 4zM10 12a2 2 0 110-4 2 2 0 010 4zM10 18a2 2 0 110-4 2 2 0 010 4z" />
                                                            </svg>
                                                        </button>
                                                    </Dropdown.Trigger>
                                                    <Dropdown.Content align="right" width="48">
                                                        <a
                                                            href={route('journals.download', jf.id)}
                                                            className="block w-full px-4 py-2 text-start text-sm leading-5 text-gray-700 transition duration-150 ease-in-out hover:bg-gray-100 dark:text-gray-300 dark:hover:bg-gray-700"
                                                        >
                                                            Download
                                                        </a>
                                                        <button
                                                            onClick={() => startRename(jf)}
                                                            className="block w-full px-4 py-2 text-start text-sm leading-5 text-gray-700 transition duration-150 ease-in-out hover:bg-gray-100 dark:text-gray-300 dark:hover:bg-gray-700"
                                                        >
                                                            Rename
                                                        </button>
                                                        <button
                                                            onClick={() => setReplacing(jf)}
                                                            className="block w-full px-4 py-2 text-start text-sm leading-5 text-red-600 transition duration-150 ease-in-out hover:bg-gray-100 dark:text-red-400 dark:hover:bg-gray-700"
                                                        >
                                                            Replace
                                                        </button>
                                                        <button
                                                            onClick={() => setConfirmDelete(jf.id)}
                                                            className="block w-full px-4 py-2 text-start text-sm leading-5 text-red-600 transition duration-150 ease-in-out hover:bg-gray-100 dark:text-red-400 dark:hover:bg-gray-700"
                                                        >
                                                            Delete
                                                        </button>
                                                    </Dropdown.Content>
                                                </Dropdown>
                                            )}
                                        </div>
                                    </div>

                                    {editing === jf.id && editError && (
                                        <p className="mt-1 text-xs text-red-400">{editError}</p>
                                    )}
                                </li>
                            ))}
                        </ul>
                    )}
                </div>
            </div>

            {importOpen && (
                <ImportJournalModal onClose={() => setImportOpen(false)} />
            )}

            {replacing && (
                <ReplaceJournalModal
                    journalId={replacing.id}
                    journalName={replacing.name}
                    onClose={() => setReplacing(null)}
                />
            )}
        </AuthenticatedLayout>
    );
}

function StatusDot({ exitCode }) {
    if (exitCode === null || exitCode === undefined) return null;
    const ok = exitCode === 0;
    return (
        <span
            title={ok ? 'Last save: valid' : 'Last save: invalid'}
            className={`inline-block h-2 w-2 rounded-full ${ok ? 'bg-green-500' : 'bg-red-500'}`}
        />
    );
}
