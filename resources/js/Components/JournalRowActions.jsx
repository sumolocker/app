import Dropdown from "@/Components/Dropdown";

export default function JournalRowActions({
    journalFile,
    confirmingDelete,
    onStartRename,
    onReplace,
    onConfirmDelete,
    onCancelDelete,
    onDelete,
}) {
    if (confirmingDelete) {
        return (
            <span className="flex items-center gap-2 text-sm">
                <span className="text-gray-400">Delete?</span>
                <button
                    onClick={onDelete}
                    className="font-medium text-red-400 hover:underline"
                >
                    Yes
                </button>
                <button
                    onClick={onCancelDelete}
                    className="font-medium text-gray-400 hover:underline"
                >
                    No
                </button>
            </span>
        );
    }

    return (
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
                    href={route("journals.download", journalFile.id)}
                    className="block w-full px-4 py-2 text-start text-sm leading-5 text-gray-700 transition duration-150 ease-in-out hover:bg-gray-100 dark:text-gray-300 dark:hover:bg-gray-700"
                >
                    Download
                </a>
                <button
                    onClick={onStartRename}
                    className="block w-full px-4 py-2 text-start text-sm leading-5 text-gray-700 transition duration-150 ease-in-out hover:bg-gray-100 dark:text-gray-300 dark:hover:bg-gray-700"
                >
                    Rename
                </button>
                <button
                    onClick={onReplace}
                    className="block w-full px-4 py-2 text-start text-sm leading-5 text-red-600 transition duration-150 ease-in-out hover:bg-gray-100 dark:text-red-400 dark:hover:bg-gray-700"
                >
                    Replace
                </button>
                <button
                    onClick={onConfirmDelete}
                    className="block w-full px-4 py-2 text-start text-sm leading-5 text-red-600 transition duration-150 ease-in-out hover:bg-gray-100 dark:text-red-400 dark:hover:bg-gray-700"
                >
                    Delete
                </button>
            </Dropdown.Content>
        </Dropdown>
    );
}
