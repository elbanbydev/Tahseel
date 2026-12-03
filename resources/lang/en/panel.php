<?php

declare(strict_types=1);

return [
    'dir' => 'ltr',
    'title' => 'Manual payments',
    'nav' => [
        'open' => 'Open',
        'approved' => 'Approved',
        'rejected' => 'Rejected',
        'expired' => 'Expired',
        'all' => 'All',
    ],
    'search_placeholder' => 'reference, order, receipt, phone, name',
    'search_button' => 'Search',
    'export_csv' => 'Export CSV',
    'empty' => 'Nothing here.',
    'table' => [
        'reference' => 'Reference',
        'amount' => 'Amount',
        'method' => 'Method',
        'customer' => 'Customer',
        'order' => 'Order',
        'status' => 'Status',
        'transfer' => 'Transfer',
        'decide' => 'Decide',
    ],
    'expired_since' => 'expired :time',
    'receipt' => 'receipt',
    'previous' => 'Previous',
    'next' => 'Next',
    'page' => 'Page :page',
    'note_optional' => 'note (optional)',
    'approve' => 'Approve',
    'reject' => 'Reject',
    'reopen' => 'Reopen',
    'reopen_why' => 'why reopen? (optional)',
    'flash' => [
        'approved' => 'Payment approved.',
        'rejected' => 'Payment rejected.',
        'already_decided' => 'That payment was already decided; nothing changed.',
        'reopened' => 'Payment reopened; it is waiting again.',
        'nothing_changed' => 'Nothing changed.',
    ],
    'status' => [
        'pending' => 'pending',
        'awaiting_review' => 'awaiting review',
        'approved' => 'approved',
        'rejected' => 'rejected',
        'expired' => 'expired',
    ],
];
