<?php

namespace App\Models\catalogos;

use Eloquent as Model;

class mh_distrito extends Model
{
    public $table = 'mh_distritos';

    protected $dates = ['created_at', 'updated_at'];

    protected $fillable = ['departamento_codigo', 'municipio_codigo', 'codigo', 'nombre'];
}
