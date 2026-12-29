<?php

/*
 * Sea containers offered by the public container fill calculator. Inside measurements in
 * inches; `max_weight_lb` is the practical cargo limit on US roads, which is lower than the
 * figure printed on the container door.
 */
return [

    'types' => [
        '20ft' => [
            'name' => '20 ft container',
            'length_in' => 232, 'width_in' => 92, 'height_in' => 94,
            'door_width_in' => 92, 'door_height_in' => 89,
            'max_weight_lb' => 40000,
        ],
        '40ft' => [
            'name' => '40 ft container',
            'length_in' => 473, 'width_in' => 92, 'height_in' => 94,
            'door_width_in' => 92, 'door_height_in' => 89,
            'max_weight_lb' => 44000,
        ],
        '40hc' => [
            'name' => '40 ft high cube',
            'length_in' => 473, 'width_in' => 92, 'height_in' => 106,
            'door_width_in' => 92, 'door_height_in' => 101,
            'max_weight_lb' => 44000,
        ],
    ],

    // Share of the inside volume that mixed cargo really fills once gaps are allowed for.
    'packing_efficiency' => 0.85,

    // Space kept in front of and behind each vehicle for lashing.
    'vehicle_gap_in' => 10,

    // Below this fill of the smallest container, sharing one costs less than hiring one.
    'shared_below_percent' => 70,

];
