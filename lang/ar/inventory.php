<?php

return [
    'adjusted' => [
        'title' => 'تسوية مخزون (:type) في :branch — :user',
        'body' => ':items — القيمة :value — السبب: :reason',
        'more' => 'و:count أصناف أخرى',
        'open' => 'عرض التسوية',
    ],
    'errors' => [
        'insufficient_stock' => 'الكمية غير كافية من ":item": المطلوب :requested والمتاح :available.',
        'already_consumed' => 'لا يمكن إلغاء الحركة لأن جزءًا من رصيد ":item" تم بيعه أو صرفه بالفعل. استخدم مستند مرتجع بدلًا من ذلك.',
        'invalid_unit' => 'الوحدة ":unit" غير مسموحة للصنف ":item".',
        'not_stock_tracked' => 'الصنف ":item" لا يُتابع مخزونه (خدمة أو كومبو).',
        'same_location' => 'لا يمكن التحويل لنفس الفرع.',
        'invalid_status' => 'لا يمكن تنفيذ هذا الإجراء على مستند حالته ":status".',
        'already_voided' => 'هذا المستند ملغي بالفعل.',
        'no_items' => 'أضف صنفًا واحدًا على الأقل.',
        'count_open' => 'يوجد جرد مفتوح لهذا الفرع (:number). أكمله أو ألغِه أولًا.',
        'count_empty' => 'لا توجد أصناف يُتابع مخزونها ضمن هذا النطاق.',
        'count_nothing' => 'لم تُسجَّل أي كمية فعلية بعد.',
        'non_positive_qty' => 'الكمية يجب أن تكون أكبر من صفر.',
    ],
];
