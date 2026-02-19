import { useState } from 'react';
import { Head, Link, router, useForm } from '@inertiajs/react';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';

export default function Index({ journalFiles }) {
    const [confirmDelete, setConfirmDelete] = useState(null);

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

    return (
        <AuthenticatedLayout
            header={
                <h2 className="text-xl font-semibold leading-tight text-gray-800 dark:text-gray-200">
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
                            className="flex-1 rounded-md border border-gray-300 bg-white px-3 py-2 text-sm shadow-sm focus:border-indigo-500 focus:outline-none focus:ring-1 focus:ring-indigo-500"
                        />
                        <button
                            type="submit"
                            disabled={processing || !data.name.trim()}
                            className="rounded-md bg-indigo-600 px-4 py-2 text-sm font-medium text-white hover:bg-indigo-500 disabled:opacity-50"
                        >
                            Create
                        </button>
                    </form>
                    {errors.name && (
                        <p className="mb-4 text-sm text-red-600">{errors.name}</p>
                    )}

                    {/* Journal list */}
                    {journalFiles.length === 0 ? (
                        <p className="text-sm text-gray-500 dark:text-gray-400">
                            No journals yet. Create one above.
                        </p>
                    ) : (
                        <ul className="divide-y divide-gray-200 rounded-lg border border-gray-200 bg-white">
                            {journalFiles.map((jf) => (
                                <li key={jf.id} className="flex items-center justify-between px-4 py-3">
                                    <Link
                                        href={route('journals.show', jf.id)}
                                        className="text-sm font-medium text-indigo-600 hover:underline dark:text-indigo-400"
                                    >
                                        {jf.name}
                                    </Link>

                                    <div className="flex items-center gap-3">
                                        <StatusDot exitCode={jf.last_validation_exit_code} />

                                        {confirmDelete === jf.id ? (
                                            <span className="flex items-center gap-2 text-sm">
                                                <span className="text-gray-500">Delete?</span>
                                                <button
                                                    onClick={() => handleDelete(jf.id)}
                                                    className="font-medium text-red-600 hover:underline"
                                                >
                                                    Yes
                                                </button>
                                                <button
                                                    onClick={() => setConfirmDelete(null)}
                                                    className="font-medium text-gray-500 hover:underline"
                                                >
                                                    No
                                                </button>
                                            </span>
                                        ) : (
                                            <button
                                                onClick={() => setConfirmDelete(jf.id)}
                                                className="text-sm text-gray-400 hover:text-red-500"
                                            >
                                                Delete
                                            </button>
                                        )}
                                    </div>
                                </li>
                            ))}
                        </ul>
                    )}
                </div>
            </div>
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
