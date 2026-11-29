{{-- Import (default) or export. Shown on the search and trade-details screens; the page script keeps both in step. --}}
<div class="direction-switch" role="group" aria-label="{{ __('Which way are the goods going?') }}">
    <button type="button" data-direction="import" aria-pressed="{{ $defaultDirection === 'import' ? 'true' : 'false' }}">{{ __('Bringing goods in') }}</button>
    <button type="button" data-direction="export" aria-pressed="{{ $defaultDirection === 'export' ? 'true' : 'false' }}">{{ __('Taking goods out') }}</button>
</div>
