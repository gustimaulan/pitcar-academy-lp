<?php

return [
    /*
     * A voucher never takes an order below this many Rupiah. DOKU's own minimum
     * differs per payment channel (virtual accounts and cards want more than
     * QRIS), so this is a safe working default until the owner confirms the
     * lowest channel they want to keep open.
     */
    'min_charge' => (int) env('VOUCHER_MIN_CHARGE', 10000),
];
