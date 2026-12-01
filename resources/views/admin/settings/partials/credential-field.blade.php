{{--
    Renders one encrypted credential field with a "Replace" / "Delete" affordance once it holds a
    value, so the admin can see at a glance that something is saved without the full secret ever
    reaching the page. Expects:
    - $name: form field name (also used for the clear_{name} hidden flag the controller reads)
    - $label: visible label text
    - $masked: CourierSetting::maskedPreview($name) result, or null when nothing is saved yet
    - $placeholder: optional placeholder for the (new value) input
--}}
<label>{{ $label }}
    <div class="credential-field" data-credential="{{ $name }}">
        @if($masked)
            <div class="credential-view" style="display:flex;align-items:center;gap:10px;min-height:38px;padding:8px 12px;border:1px solid #cbdcd0;border-radius:.25rem;background:#f7faf8">
                <code style="letter-spacing:1px">{{ $masked }}</code>
                <span style="flex:1"></span>
                <button type="button" class="btn secondary small" data-credential-replace>Replace</button>
                <button type="button" class="btn secondary small" style="color:#b42318;border-color:#f3c9c4" data-credential-delete>Delete</button>
            </div>
            <div class="credential-edit" hidden style="display:flex;gap:10px;align-items:center">
                <input class="form-input" name="{{ $name }}" type="password" autocomplete="new-password" placeholder="{{ $placeholder ?? 'Enter new value' }}" style="flex:1">
                <button type="button" class="btn secondary small" data-credential-cancel>Cancel</button>
            </div>
            <div class="credential-pending-delete" hidden style="display:flex;align-items:center;gap:10px;min-height:38px;padding:8px 12px;border:1px dashed #f3c9c4;border-radius:.25rem;background:#fdf3f2">
                <span class="muted" style="color:#b42318">Will be deleted when you save.</span>
                <span style="flex:1"></span>
                <button type="button" class="btn secondary small" data-credential-undo>Undo</button>
            </div>
            <input type="hidden" name="clear_{{ $name }}" value="0" data-credential-clear-flag>
        @else
            <input class="form-input" name="{{ $name }}" type="password" autocomplete="new-password" placeholder="{{ $placeholder ?? 'Not set' }}">
        @endif
    </div>
</label>
