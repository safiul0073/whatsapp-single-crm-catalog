<?php

/*
|--------------------------------------------------------------------------
| FashionFiest Smart Fit
|--------------------------------------------------------------------------
| Everything is in centimetres and kilograms, measured all the way round the body or garment.
|
| "body" holds the averages that a missing measurement is estimated from:
|   measurement = average + per_kg * (weight - average weight) + per_cm * (height - average height)
| plus what the chosen body type adds. The adult averages follow the ANSUR II US body survey and the
| child ones follow standard child size tables (height 104-164 cm), all rounded. They are a starting
| point: "spread" is how far a real person can easily be from the estimate.
|
| "ease" is the room a garment has on top of the body. Owners can change ease, preference and
| stretch per store in Commerce > Smart Fit.
*/

return [
    'body' => [
        'men' => [
            'height' => 175.6, 'weight' => 85.5, 'growth' => 2.0, 'heights' => [145, 210],
            'measurements' => [
                'chest' => ['average' => 105.9, 'per_kg' => 0.60, 'per_cm' => -0.30, 'spread' => 3.5],
                'waist' => ['average' => 94.1, 'per_kg' => 0.78, 'per_cm' => -0.45, 'spread' => 5.0],
                'hip' => ['average' => 102.3, 'per_kg' => 0.53, 'per_cm' => -0.10, 'spread' => 3.0],
                'inseam' => ['average' => 79.0, 'per_kg' => 0.0, 'per_cm' => 0.55, 'spread' => 3.0],
            ],
        ],
        'women' => [
            'height' => 162.8, 'weight' => 67.8, 'growth' => 2.0, 'heights' => [135, 200],
            'measurements' => [
                'chest' => ['average' => 94.7, 'per_kg' => 0.68, 'per_cm' => -0.30, 'spread' => 4.0],
                // The survey measures at the navel; clothes sit at the natural waist, about 7 cm smaller.
                'waist' => ['average' => 79.0, 'per_kg' => 0.80, 'per_cm' => -0.35, 'spread' => 5.0],
                'hip' => ['average' => 102.1, 'per_kg' => 0.66, 'per_cm' => -0.15, 'spread' => 3.5],
                'inseam' => ['average' => 73.0, 'per_kg' => 0.0, 'per_cm' => 0.50, 'spread' => 3.0],
            ],
        ],
        'children' => [
            'height' => 128.0, 'weight' => 26.0, 'growth' => 2.7, 'heights' => [80, 172],
            'measurements' => [
                'chest' => ['average' => 64.0, 'per_kg' => 0.57, 'per_cm' => 0.167, 'spread' => 2.5],
                'waist' => ['average' => 57.0, 'per_kg' => 0.55, 'per_cm' => 0.0, 'spread' => 3.0],
                'hip' => ['average' => 68.0, 'per_kg' => 0.71, 'per_cm' => 0.167, 'spread' => 2.5],
                'inseam' => ['average' => 57.0, 'per_kg' => 0.0, 'per_cm' => 0.54, 'spread' => 2.0],
            ],
        ],
    ],

    // What a body type adds to the estimate. Children get 60% of it.
    'body_types' => [
        'slim' => ['chest' => -2.5, 'waist' => -2.5, 'hip' => -1.0],
        'regular' => [],
        'broad' => ['chest' => 4.0, 'waist' => -1.0, 'hip' => 0.0],
    ],

    'rules' => [
        'men' => [
            'chest' => ['slim' => 4, 'regular' => 10, 'relaxed' => 14, 'oversized' => 22],
            'hip' => ['slim' => 4, 'regular' => 8, 'relaxed' => 12, 'oversized' => 16],
            'waist' => 2,
            'preference' => ['slim' => -4, 'loose' => 5],
        ],
        'women' => [
            'chest' => ['slim' => 2, 'regular' => 8, 'relaxed' => 12, 'oversized' => 20],
            'hip' => ['slim' => 3, 'regular' => 6, 'relaxed' => 10, 'oversized' => 15],
            'waist' => 2,
            'preference' => ['slim' => -4, 'loose' => 5],
        ],
        'children' => [
            'chest' => ['slim' => 4, 'regular' => 8, 'relaxed' => 12, 'oversized' => 16],
            'hip' => ['slim' => 4, 'regular' => 8, 'relaxed' => 10, 'oversized' => 14],
            'waist' => 2,
            'preference' => ['slim' => -2, 'loose' => 3],
        ],
    ],

    // How much further the fabric can go, in percent.
    'stretch' => ['none' => 0, 'low' => 5, 'medium' => 10, 'high' => 20],

    // An elastic waistband is made smaller than the body and opens up to this percent.
    'elastic_waist' => ['relaxed_percent' => 92, 'stretch_percent' => 35],

    // Buyers' answers needed before the admin page suggests a change, and the share that must agree.
    'feedback' => ['min_replies' => 10, 'agree_percent' => 60],

    // Approved answers needed before shoppers see "Most buyers say…".
    'public_replies' => 5,
];
