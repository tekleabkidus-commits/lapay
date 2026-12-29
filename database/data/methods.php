<?php

declare(strict_types=1);

/*
 | The payment methods offered at the start (owner decision 2). [code, name, account number pattern, hint for the payer].
 | Names, limits, order and hints can be changed on screen; codes stay as they are.
*/
$phone = '^(\+?251|0)?[79]\d{8}$';
$bank = '^\d{8,16}$';

return [
    ['TELEBIRR', 'Telebirr', $phone, 'Open Telebirr and choose Send Money.'],
    ['CBE', 'Commercial Bank of Ethiopia', '^1000\d{9}$', 'Use CBE Mobile Banking or a branch transfer.'],
    ['CBE_BIRR', 'CBE Birr', $phone, 'Open CBE Birr and choose Send Money.'],
    ['MPESA', 'M-Pesa', $phone, 'Open M-Pesa and choose Send Money.'],
    ['AWASH', 'Awash Bank', $bank, 'Use Awash mobile banking or a branch transfer.'],
    ['DASHEN', 'Dashen Bank', $bank, 'Use Amole / Dashen mobile banking or a branch transfer.'],
    ['ABYSSINIA', 'Bank of Abyssinia', $bank, 'Use BoA mobile banking or a branch transfer.'],
    ['COOPBANK', 'Cooperative Bank of Oromia', $bank, 'Use Coopay or a branch transfer.'],
    ['HIBRET', 'Hibret Bank', $bank, 'Use Hibir mobile banking or a branch transfer.'],
    ['WEGAGEN', 'Wegagen Bank', $bank, 'Use Wegagen mobile banking or a branch transfer.'],
    ['NIB', 'Nib International Bank', $bank, 'Use Nib mobile banking or a branch transfer.'],
    ['ZEMEN', 'Zemen Bank', $bank, 'Use Zemen mobile banking or a branch transfer.'],
    ['BUNNA', 'Bunna Bank', $bank, 'Use Bunna mobile banking or a branch transfer.'],
    ['OROMIA', 'Oromia Bank', $bank, 'Use Oromia mobile banking or a branch transfer.'],
    ['ABAY', 'Abay Bank', $bank, 'Use Abay mobile banking or a branch transfer.'],
];
