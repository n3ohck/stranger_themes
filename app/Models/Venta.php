<?php

namespace App\Models;

use App\Scopes\SucursalFilterScope;
use Backpack\CRUD\app\Models\Traits\CrudTrait;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Venturecraft\Revisionable\RevisionableTrait;

class Venta extends Model
{
    use CrudTrait, SoftDeletes, RevisionableTrait;

    /*
    |--------------------------------------------------------------------------
    | GLOBAL VARIABLES
    |--------------------------------------------------------------------------
    */

    /** Fecha de la primera reservación de la venta: el día que cuenta una venta en línea. */
    private const PRIMERA_VISITA = '(select min(r.fecha) from reservas r'
        . ' where r.venta_id = ventas.id and r.deleted_at is null)';

    public $search;
    protected $table = 'ventas';
    protected $primaryKey = 'id';
    // public $timestamps = false;
    protected $guarded = ['id'];
    protected $fillable = [
        'user_id',
        'user_id_cancelacion',
        'descuento_id',
        'sucursal_id',
        'origen',
        'apertura_id',
        'venta_original_id',
        'folio',
        'folio_consecutivo',
        'referencia_pago',
        'total',
        'codigo_descuento',
        'descuento',
        'porcentaje_descuento',
        'estatus',
        'fecha_cancelacion',
        'comentario_cancelacion',
        'nombre',
        'email',
        'telefono',
        'created_at'
    ];
    // protected $hidden = [];
    protected $dates = [
        'created_at',
        'updated_at',
        'deleted_at',
        'fecha_cancelacion',
    ];

    protected $casts = [
        'total' => 'float',
        'descuento' => 'float',
        'porcentaje_descuento' => 'float',
        'created_at' => 'datetime',
    ];

    protected $appends = [
        'total_con_descuento'
    ];

    /*
    |--------------------------------------------------------------------------
    | FUNCTIONS
    |--------------------------------------------------------------------------
    */
    protected static function booted()
    {
        static::addGlobalScope(new SucursalFilterScope);
    }

    /*
    |--------------------------------------------------------------------------
    | RELATIONS
    |--------------------------------------------------------------------------
    */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function userCancelacion(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id_cancelacion');
    }

    public function descuento(): BelongsTo
    {
        return $this->belongsTo(Descuento::class);
    }

    public function descuentoEntity(): BelongsTo
    {
        return $this->belongsTo(Descuento::class);
    }

    public function sucursal(): BelongsTo
    {
        return $this->belongsTo(Sucursal::class);
    }

    public function apertura(): BelongsTo
    {
        return $this->belongsTo(Apertura::class);
    }

    public function productos(): HasMany
    {
        return $this->hasMany(VentaProducto::class);
    }

    public function pagos(): HasMany
    {
        return $this->hasMany(VentaPago::class);
    }

    public function reservaciones(): HasMany
    {
        return $this->hasMany(Reserva::class);
    }

    /** Venta cuya reservación amplía esta, si es una ampliación. */
    public function ventaOriginal(): BelongsTo
    {
        return $this->belongsTo(Venta::class, 'venta_original_id');
    }

    /** Cobros de personas que se sumaron después a las reservaciones de esta venta. */
    public function ampliaciones(): HasMany
    {
        return $this->hasMany(Venta::class, 'venta_original_id');
    }

    /*
    |--------------------------------------------------------------------------
    | SCOPES
    |--------------------------------------------------------------------------
    */
    /**
     * Ventas del sitio web de una sucursal cuya primera visita cae en la ventana
     * (desde, hasta]. Una venta en línea cuenta el día de su reservación, no el
     * de la compra: así la ven el historial y el corte, igual que los reportes del
     * panel. El límite inferior es exclusivo para que una venta justo en el cierre
     * de un corte no entre también en el siguiente.
     *
     * Solo quita el scope de sucursal: withoutGlobalScopes() también quitaba el
     * de SoftDeletes y contaba ventas borradas.
     */
    public function scopeEnLineaConVisitaEntre($query, int $sucursalId, $desde, $hasta)
    {
        return $query
            ->withoutGlobalScope(SucursalFilterScope::class)
            ->where('sucursal_id', $sucursalId)
            ->where('origen', 'web')
            ->whereRaw(self::PRIMERA_VISITA . ' > ?', [Carbon::parse($desde)])
            ->whereRaw(self::PRIMERA_VISITA . ' <= ?', [Carbon::parse($hasta)]);
    }

    /**
     * Ventas del sitio web canceladas en la ventana (desde, hasta] que ya habían
     * entrado activas en un corte cerrado: su primera visita es anterior a
     * $contadaHasta, el cierre de ese corte. El corte de la ventana las resta.
     *
     * Las canceladas antes de que cierre el corte de su visita no se suman nunca
     * (ese corte solo cuenta las activas), así que tampoco se restan: cada venta
     * se suma y se resta una vez, o ninguna.
     */
    public function scopeEnLineaCanceladaEntre($query, int $sucursalId, $contadaHasta, $desde, $hasta)
    {
        return $query
            ->withoutGlobalScope(SucursalFilterScope::class)
            ->where('sucursal_id', $sucursalId)
            ->where('origen', 'web')
            ->where('estatus', 'cancelado')
            ->where('fecha_cancelacion', '>', Carbon::parse($desde))
            ->where('fecha_cancelacion', '<=', Carbon::parse($hasta))
            ->whereRaw(self::PRIMERA_VISITA . ' <= ?', [Carbon::parse($contadaHasta)]);
    }

    /**
     * Ventas que estaban activas en un momento dado: las activas y las canceladas
     * después. Al recalcular un corte cerrado, una cancelación posterior no debe
     * cambiar lo que el corte contó (se resta en el turno en que ocurre).
     */
    public function scopeActivaAl($query, $momento)
    {
        return $query->where(fn ($q) => $q
            ->where('estatus', 'activo')
            ->orWhere(fn ($cancelada) => $cancelada
                ->where('estatus', 'cancelado')
                ->where('fecha_cancelacion', '>', Carbon::parse($momento))));
    }

    public function scopeSearch($query, $search)
    {
        $this->search = $search;
        return $query
            ->when($this->search->folio, function ($query) {
                return $query->where('folio', $this->search->folio);
            })
            ->when($this->search->start_date, function ($query) {
                return $query->where('created_at', '>=', $this->search->start_date);
            })
            ->when($this->search->end_date, function ($query) {
                return $query->where('created_at', '<=', $this->search->end_date);
            })
            ->when($this->search->status, function ($query) {
                return $query->where('estatus', $this->search->status);
            })
            ->when($this->search->venta_id, function ($query) {
                return $query->where('id', $this->search->venta_id);
            })
            ->when($this->search->user_id, function ($query) {
                return $query->where('user_id', $this->search->user_id);
            });
    }

    public function scopeFilters($query, $search)
    {
        $search['dates'][0] = Carbon::parse($search['dates'][0])->startOfDay();
        $search['dates'][1] = Carbon::parse($search['dates'][1])->endOfDay();
        $query->when(isset($search['dates']), function ($query) use ($search) {
            $query->whereBetween('created_at', $search['dates']);
        });

        $query->when(isset($search['estatus']), function ($query) use ($search) {
            $query->where('estatus', $search['estatus']);
        });

        $query->when(isset($search['sucursal']), function ($query) use ($search) {
            $query->where('sucursal_id', $search['sucursal']);
        });
    }
    /*
    |--------------------------------------------------------------------------
    | ACCESSORS
    |--------------------------------------------------------------------------
    */

    /*
    |--------------------------------------------------------------------------
    | MUTATORS
    |--------------------------------------------------------------------------
    */
    public function getCreatedAtAttribute($value)
    {
        return Carbon::parse($value)->format('Y-m-d H:i:s');
    }

    public function getTotalConDescuentoAttribute(){
        $descuento = !(isset($this->attributes['descuento'])) ? 0 : $this->attributes['descuento'];
        $venta = !(isset($this->attributes['total'])) ? 0 : $this->attributes['total'];
        return $venta - $descuento;
    }
}
