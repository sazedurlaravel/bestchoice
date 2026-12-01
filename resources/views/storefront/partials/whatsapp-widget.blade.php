@php
    $widgetPhone = preg_replace('/\D+/', '', (string) ($storeSettings['whatsapp_number'] ?? $storeSettings['phone'] ?? ''));
    if (str_starts_with($widgetPhone, '0')) {
        $widgetPhone = '88'.$widgetPhone;
    }
    $widgetMessage = $storeSettings['whatsapp_message'] ?? 'আসসালামু আলাইকুম, Best Choice Online Shopping সম্পর্কে জানতে চাই।';
@endphp

@if(strlen($widgetPhone) >= 11)
    <a class="whatsapp-widget"
       href="https://wa.me/{{ $widgetPhone }}?text={{ urlencode($widgetMessage) }}"
       target="_blank"
       rel="noopener noreferrer"
       aria-label="WhatsApp-এ আমাদের সঙ্গে কথা বলুন">
        <i class="fa-brands fa-whatsapp" aria-hidden="true"></i>
        <span>WhatsApp-এ কথা বলুন</span>
    </a>
@endif
