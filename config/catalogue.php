<?php

/*
 * Categories for "Browse products" on the trader screens. A product's category comes from its
 * HS code: the longest prefix listed below wins (so "7323" pots go to Household even though
 * chapter 73 is Metals), and anything unlisted is "other". Categories show in this order.
 *
 * Labels are English; the trader page translates them through __() (docs/TRANSLATION_REQUEST.md).
 * Changing a category never changes a charge: it only decides where a product is listed.
 */

// HS chapters 01–24: food, drink and tobacco.
$food = array_map(fn (int $c) => sprintf('%02d', $c), range(1, 24));

return [
    'categories' => [
        'food' => [
            'label' => 'Food and drink',
            'prefixes' => [...$food, '2501'],   // + salt
        ],
        'household' => [
            'label' => 'Household and personal care',
            'prefixes' => ['33', '34', '39', '48', '6301', '7323'],   // cosmetics, soap and detergent, plastics, paper, blankets, pots
        ],
        'clothing' => [
            'label' => 'Clothes, shoes and hair',
            'prefixes' => ['61', '62', '63', '64', '65', '66', '67'],
        ],
        'electrical' => [
            'label' => 'Phones, electrical and solar',
            'prefixes' => ['84', '85'],
        ],
        'building' => [
            'label' => 'Building and hardware',
            'prefixes' => ['2523', '68', '69', '70', '7210', '7308', '7317', '7318'],   // cement, stone, ceramics, glass, roofing, nails, bolts
        ],
        'transport' => [
            'label' => 'Bicycles and transport',
            'prefixes' => ['87'],
        ],
        'timber' => [
            'label' => 'Timber, charcoal and wood',
            'prefixes' => ['44'],
        ],
        'hides' => [
            'label' => 'Hides and skins',
            'prefixes' => ['41'],
        ],
        'precious' => [
            'label' => 'Gold, gemstones and precious metals',
            'prefixes' => ['71'],
        ],
        'ores' => [
            'label' => 'Ores, minerals and slag',
            'prefixes' => ['25', '26'],
        ],
        'metals' => [
            'label' => 'Metals and scrap',
            'prefixes' => ['72', '73', '74', '75', '76', '78', '79', '80', '81'],
        ],
        'other' => [
            'label' => 'Other goods',
            'prefixes' => [],   // everything not listed above
        ],
    ],
];
