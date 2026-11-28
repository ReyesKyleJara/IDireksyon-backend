{{--
    Delete button and confirmation for one office. Super admins only.
    $office: the office. $blocked: why it cannot be deleted, or null.
--}}
@can('access-cms')
    <div x-data class="inline-block">
        <button type="button" @click="$refs.dialog.showModal()" class="admin-secondary !border-red-200 !text-red-700 hover:!bg-red-50" aria-label="Delete {{ $office->name }}">Delete</button>

        <dialog x-ref="dialog" class="m-auto w-[calc(100vw-2rem)] max-w-lg rounded-xl bg-white p-0 text-left shadow-xl backdrop:bg-slate-900/50">
            <div class="p-5 sm:p-6">
                <h2 class="break-words text-lg font-bold text-slate-900">Delete {{ $office->name }}?</h2>

                <p class="mt-4 text-sm text-slate-700">This removes the office from linked IDs and documents, including their office-specific service notes. If verification history exists, the office and history stay in the CMS.</p>
                <form method="POST" action="{{ route('admin.offices.destroy', $office) }}" class="mt-5 flex flex-wrap justify-end gap-3">
                    @csrf
                    @method('DELETE')
                    <button type="button" autofocus @click="$refs.dialog.close()" class="admin-secondary">Cancel</button>
                    <button type="submit" class="admin-primary !bg-red-700 hover:!bg-red-800">Delete</button>
                </form>
            </div>
        </dialog>
    </div>
@endcan
