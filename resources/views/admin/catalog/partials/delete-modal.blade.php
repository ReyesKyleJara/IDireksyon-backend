@can('access-cms')
    @error('catalog_deletion')<p role="alert" class="mb-4 rounded-lg bg-red-50 px-3 py-2 text-sm text-red-700">{{ $message }}</p>@enderror
    <div x-data>
        <button type="button" @click="$refs.dialog.showModal()" class="admin-secondary !border-red-200 !text-red-700 hover:!bg-red-50">Delete</button>

        <dialog x-ref="dialog" aria-labelledby="catalog-delete-title" class="m-auto w-[calc(100vw-2rem)] max-w-lg rounded-xl bg-white p-0 text-left shadow-xl backdrop:bg-slate-900/50">
            <div class="p-5 sm:p-6">
                <h2 id="catalog-delete-title" class="break-words text-lg font-bold text-slate-900">Delete {{ $governmentId->name }}?</h2>
                <p class="mt-3 text-sm leading-relaxed text-slate-700">This permanently deletes the entry. If it has saved resident data or verification history, it will be hidden from residents and kept in the CMS.</p>
                <form method="POST" action="{{ route($recordRoutes.'.remove', $governmentId) }}" class="mt-5 flex flex-wrap justify-end gap-3">
                    @csrf
                    @method('DELETE')
                    <button type="button" autofocus @click="$refs.dialog.close()" class="admin-secondary">Cancel</button>
                    <button type="submit" class="admin-primary !bg-red-700 hover:!bg-red-800">Delete</button>
                </form>
            </div>
        </dialog>
    </div>
@endcan
