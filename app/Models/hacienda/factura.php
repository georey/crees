<?php
namespace App\Models\hacienda;

use Eloquent as Model;
use Illuminate\Support\Facades\DB;

class factura extends Model
{
    public $table = "mh_factura";
    protected $dates = ['created_at', 'updated_at'];
    public $fillable = [
        "cliente_id", "estado", "numero_control", "codigo_generacion", "json","sello_recepcion","respuesta_mh","mh_response","respuesta_anulacion","tipo_dte", "version_dte", "version_anulacion"
    ];
    protected $casts = [];
    public static $rules = [];

    public function cliente()
    {
        return $this->belongsTo('App\Models\principal\cliente', 'cliente_id');
    }


    /**
     * Obtiene la secuencia correlativa para el tipo de DTE y año actual.
     * @param string $tipoDte ("01", "03", "14", etc)
     * @return int
     */
    public static function secuencia($tipoDte)
    {
        $anio = date('Y');
        $count = DB::table('mh_factura')
            ->where('tipo_dte', (int) $tipoDte)
            ->whereYear('created_at', '=', $anio)
            ->count();
        return $count + 1;
    }

    
    public static function getFacturas($fecha_inicio = null, $fecha_fin = null)
    {
        $prestamo = factura::select('mh_factura.*')
            ->addSelect(DB::raw("CONCAT(COALESCE(clientes.nombre, ''), ' ', COALESCE(clientes.apellido, '')) as nombre_completo"))
            ->addSelect(DB::raw("
                CASE mh_factura.estado
                    WHEN " . estadoFactura::CREADA . " THEN 'Creada'
                    WHEN " . estadoFactura::ENVIADA . " THEN 'Enviada'
                    WHEN " . estadoFactura::RECHAZADA . " THEN 'Rechazada'
                    WHEN " . estadoFactura::CERTIFICADA . " THEN 'Certificada'
                    WHEN " . estadoFactura::PENDIENTE . " THEN 'Pendiente'
                    WHEN " . estadoFactura::CLIENTE . " THEN 'Cliente'
                    WHEN " . estadoFactura::ANULADA . " THEN 'Anulada'
                    ELSE 'Desconocido'
                END as estado_nombre
            "))
            ->addSelect(DB::raw("DATE_FORMAT(mh_factura.created_at, '%d/%m/%Y') as fecha_factura"))
            ->leftJoin('clientes', 'mh_factura.cliente_id', '=', 'clientes.id');

        // Filtrar por fechas si se proporcionan
        if ($fecha_inicio && $fecha_fin) {
            $inicio = \DateTime::createFromFormat('d-m-Y', $fecha_inicio);
            $fin = \DateTime::createFromFormat('d-m-Y', $fecha_fin);
            if ($inicio && $fin) {
                $inicio_str = $inicio->format('Y-m-d') . ' 00:00:00';
                $fin_str = $fin->format('Y-m-d') . ' 23:59:59';
                $prestamo->whereBetween('mh_factura.created_at', [$inicio_str, $fin_str]);
            }
        }
        return $prestamo;
    }

    public function getJsonDecode(){
        return json_decode($this->json);
    }

    /**
     * El tipo de DTE se conserva dentro del JSON firmado; no existe como
     * columna en mh_factura. Se expone como atributo para mantener la
     * compatibilidad con los consumidores actuales del modelo.
     */
    public function getTipoDteAttribute()
    {
        if (array_key_exists('tipo_dte', $this->attributes) && $this->attributes['tipo_dte'] !== null) {
            return str_pad((string) $this->attributes['tipo_dte'], 2, '0', STR_PAD_LEFT);
        }

        $data = $this->getJsonDecode();

        if (!isset($data->identificacion->tipoDte)) {
            return null;
        }

        return str_pad((string) $data->identificacion->tipoDte, 2, '0', STR_PAD_LEFT);
    }

    public function getDestinatario(){       
        $data = $this->getJsonDecode();
        return isset($data->sujetoExcluido) ? $data->sujetoExcluido : $data->receptor;
    }

    
}
