<iframe
    @isset($html) srcdoc="{{ $html }}" @else src="{{ $url }}" @endisset
    title="{{ $titulo ?? 'Vista previa del comprobante' }}"
    style="width: 100%; height: 75vh; border: 0; background: #e5e7eb;"
></iframe>
