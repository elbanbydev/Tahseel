<?php

declare(strict_types=1);

return [
    'dir' => 'rtl',
    'title' => 'المدفوعات اليدوية',
    'nav' => [
        'open' => 'المفتوحة',
        'approved' => 'المقبولة',
        'rejected' => 'المرفوضة',
        'expired' => 'المنتهية',
        'all' => 'الكل',
    ],
    'search_placeholder' => 'المرجع، الطلب، الإيصال، الموبايل، الاسم',
    'search_button' => 'بحث',
    'export_csv' => 'تصدير CSV',
    'empty' => 'لا يوجد شيء هنا.',
    'table' => [
        'reference' => 'المرجع',
        'amount' => 'المبلغ',
        'method' => 'الطريقة',
        'customer' => 'العميل',
        'order' => 'الطلب',
        'status' => 'الحالة',
        'transfer' => 'التحويل',
        'decide' => 'القرار',
    ],
    'expired_since' => 'انتهت :time',
    'receipt' => 'الإيصال',
    'previous' => 'السابق',
    'next' => 'التالي',
    'page' => 'صفحة :page',
    'note_optional' => 'ملاحظة (اختياري)',
    'approve' => 'قبول',
    'reject' => 'رفض',
    'reopen' => 'إعادة فتح',
    'reopen_why' => 'لماذا إعادة الفتح؟ (اختياري)',
    'flash' => [
        'approved' => 'تم قبول الدفعة.',
        'rejected' => 'تم رفض الدفعة.',
        'already_decided' => 'هذه الدفعة اتخذ قرارها بالفعل؛ لم يتغير شيء.',
        'reopened' => 'أعيد فتح الدفعة؛ وهي في الانتظار من جديد.',
        'nothing_changed' => 'لم يتغير شيء.',
    ],
    'status' => [
        'pending' => 'في الانتظار',
        'awaiting_review' => 'في انتظار المراجعة',
        'approved' => 'مقبولة',
        'rejected' => 'مرفوضة',
        'expired' => 'منتهية',
    ],
];
