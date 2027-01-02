<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Визит посетителя на сайт с источником перехода. */
class TrafficVisit extends Model
{
    public $timestamps = false;

    protected $guarded = ['id'];

    protected $casts = ['visited_at' => 'datetime'];
}
