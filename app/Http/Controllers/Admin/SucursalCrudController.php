<?php

namespace App\Http\Controllers\Admin;

use App\Http\Requests\SucursalRequest;
use App\Models\Sucursal;
use App\Models\User;
use Backpack\CRUD\app\Http\Controllers\CrudController;
use Backpack\CRUD\app\Library\CrudPanel\CrudPanelFacade as CRUD;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Prologue\Alerts\Facades\Alert;

/**
 * Class SucursalCrudController
 * @package App\Http\Controllers\Admin
 * @property-read \Backpack\CRUD\app\Library\CrudPanel\CrudPanel $crud
 */
class SucursalCrudController extends CrudController
{
    use \Backpack\CRUD\app\Http\Controllers\Operations\ListOperation;
    use \Backpack\CRUD\app\Http\Controllers\Operations\CreateOperation;
    use \Backpack\CRUD\app\Http\Controllers\Operations\UpdateOperation;
    use \Backpack\CRUD\app\Http\Controllers\Operations\DeleteOperation;

    /**
     * Configure the CrudPanel object. Apply settings to all operations.
     *
     * @return void
     */
    public function setup()
    {
        CRUD::setModel(\App\Models\Sucursal::class);
        CRUD::setRoute(config('backpack.base.route_prefix') . '/sucursal');
        CRUD::setEntityNameStrings('Sucursal', 'Sucursales');
        if( !backpack_user()->can('configuraciones.ver') ){
            Alert::warning('No tienes permisos para ver las configuraciones')->flash();
            $this->crud->denyAccess('list');
        }
    }

    /**
     * Define what happens when the List operation is loaded.
     *
     * @see  https://backpackforlaravel.com/docs/crud-operation-list-entries
     * @return void
     */
    protected function setupListOperation()
    {
        $this->crud->addColumns([
            [
                'name'      => 'logotipo', // The db column name
                'label'     => 'Logotipo', // Table column heading
                'type'      => 'image',
            ],
            [
                'name'  => 'razon_social',
                'label' => 'Razon social',
                'type'  => 'text'
            ],
            [
                'name'  => 'prefijo_folio',
                'label' => 'Prefijo de folio',
                'type'  => 'text'
            ],
            [
                'name'  => 'slug',
                'label' => 'Nombre en la URL',
                'type'  => 'text'
            ],
            [
                'name'  => 'email',
                'label' => 'Email',
                'type'  => 'text'
            ],
            [
                'name'  => 'horarios',
                'label' => 'Horarios',
                'type'  => 'table',
                'columns' => [
                    'dia'    => 'Dia',
                    'hora_entrada'  => 'Hora Apertura',
                    'hora_salida'    => 'Hora Cierre'
                ]
            ],
            [
                'name'  => 'created_at',
                'label' => 'Fecha Registro',
                'type'  => 'text'
            ],
        ]);
        /**
         * Columns can be defined using the fluent syntax or array syntax:
         * - CRUD::column('price')->type('number');
         * - CRUD::addColumn(['name' => 'price', 'type' => 'number']);
         */
    }

    /**
     * Define what happens when the Create operation is loaded.
     *
     * @see https://backpackforlaravel.com/docs/crud-operation-create
     * @return void
     */
    protected function setupCreateOperation()
    {
        CRUD::setValidation(SucursalRequest::class);
        $this->crud->addFields([
            [   // Text
                'name'  => 'razon_social',
                'label' => "Razon social",
                'type'  => 'text',
                'hint'       => 'Nombre de la sucursal.', // helpful text, show up after input
                'placeholder' => 'Nombre de la sucursal',
            ],
            [   // Text
                'name'  => 'prefijo_folio',
                'label' => "Prefijo de folio",
                'type'  => 'text',
                'hint'  => 'Iniciales que encabezan los folios de venta de esta sucursal, por ejemplo PV para PV-1, PV-2. Debe ser distinto al de las demás sucursales y no conviene cambiarlo una vez que la sucursal empezó a vender.',
                'placeholder' => 'PV',
                'attributes' => ['maxlength' => 8, 'style' => 'text-transform: uppercase;'],
            ],
            [   // Text
                'name'  => 'slug',
                'label' => "Nombre en la URL",
                'type'  => 'text',
                'hint'  => 'Identifica a la sucursal en la pantalla de horarios del mostrador: ' . url('/horarios') . '/<b>plaza-vallarta</b>. Minúsculas, números y guiones. Sin nombre la sucursal no tiene pantalla. Cambiarlo rompe la dirección que ya tengan guardada las tabletas.',
                'placeholder' => 'plaza-vallarta',
                'attributes' => ['maxlength' => 120, 'style' => 'text-transform: lowercase;'],
            ],
            [   // Text
                'name'  => 'rfc',
                'label' => "RFC",
                'type'  => 'text',
                'hint'       => 'Registro federal de causantes.', // helpful text, show up after input
                'placeholder' => 'RFC de la sucursal',
            ],
            [   // Text
                'name'  => 'email',
                'label' => "Email",
                'type'  => 'text',
                'hint'       => 'Correo electronico.', // helpful text, show up after input
                'placeholder' => 'Correo electronico'
            ],
            [   // Text
                'name'  => 'telefono',
                'label' => "Telefono",
                'type'  => 'text',
                'hint'       => 'Telefono.', // helpful text, show up after input
                'placeholder' => 'Telefono'
            ],
            [   // Text
                'name'  => 'direccion',
                'label' => "Direccion",
                'type'  => 'textarea',
                'hint'       => 'Direccion completa.', // helpful text, show up after input
                'placeholder' => 'Direccion completa.',
            ],
            [   // repeatable
                'name'  => 'horarios',
                'label' => 'Horarios',
                'type'  => 'repeatable',
                'fields' => [
                    [
                        'name'        => 'dia',
                        'label'       => "Dia",
                        'type'        => 'select2_from_array',
                        'options'     => [
                            'lunes' => 'Lunes',
                            'martes' => 'Martes',
                            'miercoles' => 'Miercoles',
                            'jueves' => 'Jueves',
                            'viernes' => 'Viernes',
                            'sabado' => 'Sabado',
                            'domingo' => 'Domingo'
                        ],
                        'allows_null' => false,
                        'wrapper' => ['class' => 'form-group col-md-3'],
                    ],
                    [
                        'name'    => 'hora_entrada',
                        'type'    => 'time',
                        'label'   => 'Hora Apertura',
                        'wrapper' => ['class' => 'form-group col-md-3'],
                    ],
                    [
                        'name'    => 'hora_salida',
                        'type'    => 'time',
                        'label'   => 'Hora Cierre',
                        'wrapper' => ['class' => 'form-group col-md-3'],
                    ],
                    [
                        // Cada cuánto sale un recorrido ese día. Es lo que define los
                        // horarios que ve el cajero en el punto de venta, la rejilla de
                        // la lista de reservas y lo que se ofrece en la tienda en línea:
                        // los tres leen de aquí, así que no pueden desincronizarse.
                        'name'        => 'intervalo_minutos',
                        'label'       => 'Un recorrido cada',
                        'type'        => 'select2_from_array',
                        'options'     => [
                            15 => 'Cada 15 minutos',
                            20 => 'Cada 20 minutos',
                            30 => 'Cada 30 minutos',
                            45 => 'Cada 45 minutos',
                            60 => 'Cada hora',
                            90 => 'Cada hora y media',
                            120 => 'Cada 2 horas',
                        ],
                        'allows_null' => false,
                        'default'     => 30,
                        'hint'        => 'Define los horarios disponibles de ese día.',
                        'wrapper' => ['class' => 'form-group col-md-3'],
                    ]
                ],
                'new_item_label'  => 'Añadir', // customize the text of the button
                'init_rows' => 7, // number of empty rows to be initialized, by default 1
                'min_rows' => 1, // minimum rows allowed, when reached the "delete" buttons will be hidden
                'max_rows' => 7, // maximum rows allowed, when reached the "new item" button will be hidden
            ],
            [
                'label' => "Logotipo",
                'name' => "logotipo",
                'type' => 'image',
                'crop' => true,
            ],
            [
                'name'  => 'ubicacion',
                'label' => "Ubicacion",
                'type'  => 'text',
                'hint'       => 'Ubicacion de la sucursal.',
                'placeholder' => 'Ubicacion de la sucursal'
            ]
        ]);

        /**
         * Fields can be defined using the fluent syntax or array syntax:
         * - CRUD::field('price')->type('number');
         * - CRUD::addField(['name' => 'price', 'type' => 'number']));
         */
    }

    /**
     * Define what happens when the Update operation is loaded.
     *
     * @see https://backpackforlaravel.com/docs/crud-operation-update
     * @return void
     */
    protected function setupUpdateOperation()
    {
        $this->setupCreateOperation();
    }

    public function fetch(Request $request)
    {
        $search_term = $request->input('q');
        return Sucursal::query()
            ->select(['id','razon_social'])
            ->when(isset($search_term), function ($q) use ($search_term) {
                $q->where('razon_social', 'LIKE', '%' . $search_term . '%');
            })
            ->orderBy('razon_social', 'DESC')
            ->paginate(10);
    }

    public function get(Request $request)
    {
        try {
            $user = $request->get('user_id');
            if( !$user ) throw new \Exception('No se ha proporcionado un usuario.');
            $user = User::find($user);
            if( !$user ) throw new \Exception('No se ha encontrado el usuario.');
            $sucursal = Sucursal::query()->where('id', $user->sucursal_id)->first();
            if( !$sucursal ) throw new \Exception('No se ha encontrado la sucursal.');
            return response()->json([
                'message' => 'Consuta exitosa.',
                'sucursal' => $sucursal
            ],200);
        }catch (\Exception $e) {
            return response()->json(['error' => $e->getMessage()], 500);
        }
    }
}
