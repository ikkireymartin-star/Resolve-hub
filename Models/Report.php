<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Report extends Model
{
    protected $table = 'reports';

    protected $primaryKey = 'report_id';

    protected $fillable = [
        'title',
        'description',
        'category',
        'location',
        'status',
        'priority',
    ];
}
