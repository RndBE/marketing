{{-- Penerima di perusahaan tujuan (wajib). --}}
<div class="mt-3">
    <label class="block text-xs font-semibold mb-1">Tertuju *</label>
    <select name="target_user_id" data-penerima-select required class="w-full rounded-xl border border-slate-200 bg-white px-3 py-2 text-sm">
        <option value="">Pilih tertuju</option>
    </select>
    @error('target_user_id') <div class="mt-1 text-xs text-red-600">{{ $message }}</div> @enderror
</div>
<script>
    (() => {
        const options = @json($penerimaOptions);
        const selected = @json((string) ($selected ?? ''));
        const company = document.querySelector('select[name="target_company_id"]');
        const user = document.querySelector('[data-penerima-select]');
        const fill = (keep) => {
            user.querySelectorAll('option:not(:first-child)').forEach((o) => o.remove());
            (options[company.value] || []).forEach((u) => user.add(new Option(u.name, u.id, false, String(u.id) === keep)));
        };
        fill(selected);
        company.addEventListener('change', () => fill(''));
    })();
</script>
