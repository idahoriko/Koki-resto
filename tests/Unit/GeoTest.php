<?php

use App\Support\Geo;

// Distance between two points on the earth (haversine), for checking that a guest's phone is near the outlet.

it('measures short distances in meters', function () {
    expect(round(Geo::meters(-7.5677, 110.8115, -7.5687, 110.8115), 1))->toBe(111.2)
        ->and(round(Geo::meters(0, 110, 0, 111)))->toBe(111195.0)
        ->and(Geo::meters(-7.5677, 110.8115, -7.5677, 110.8115))->toBe(0.0);
});

it('says how far in words people read', function () {
    expect(Geo::readable(56))->toBe('56 m')
        ->and(Geo::readable(1112))->toBe('1,1 km')
        ->and(Geo::readable(23456))->toBe('23 km');
});
