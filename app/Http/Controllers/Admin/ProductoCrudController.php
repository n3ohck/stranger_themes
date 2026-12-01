<?php

namespace App\Http\Controllers\Admin;

use App\Http\Requests\ProductoRequest;
use App\Models\Producto;
use App\Models\Sucursal;
use Backpack\CRUD\app\Http\Controllers\CrudController;
use Backpack\CRUD\app\Library\CrudPanel\CrudPanelFacade as CRUD;
use Illuminate\Http\Request;
use Prologue\Alerts\Facades\Alert;

/**
 * Class ProductoCrudController
 * @package App\Http\Controllers\Admin
 * @property-read \Backpack\CRUD\app\Library\CrudPanel\CrudPanel $crud
 */
class ProductoCrudController extends CrudController
{
    use \Backpack\CRUD\app\Http\Controllers\Operations\ListOperation;
    use \Backpack\CRUD\app\Http\Controllers\Operations\CreateOperation;
    use \Backpack\CRUD\app\Http\Controllers\Operations\UpdateOperation;
    use \Backpack\CRUD\app\Http\Controllers\Operations\DeleteOperation;

    /**
     * Configure the CrudPanel object. Apply settings to all operations.
     *
     * @return \Illuminate\Contracts\Foundation\Application|\Illuminate\Http\RedirectResponse|\Illuminate\Routing\Redirector|void
     */
    public function setup()
    {
        // Estos controladores sirven al panel y también a endpoints de API que se
        // consumen sin sesión. Aquí se hacía Auth::loginUsingId(1) cuando no había
        // usuario, para que las llamadas a ->can() de más abajo no reventaran: eso
        // dejaba autenticada como administrador a cualquier petición anónima, y con
        // varias sucursales además aplicaba el filtro de la sucursal 1 a consultas
        // públicas de otras sucursales. Los permisos solo se evalúan si hay usuario;
        // las rutas de API no dependen de ellos.

        CRUD::setModel(\App\Models\Producto::class);
        CRUD::setRoute(config('backpack.base.route_prefix') . '/producto');
        CRUD::setEntityNameStrings('producto', 'productos');
        if (backpack_user()) {
            if( !backpack_user()->can('productos.ver') ){
                Alert::warning('No tienes permisos para ver los productos')->flash();
                $this->crud->denyAccess('list');
            }

            if( !backpack_user()->can('productos.crear') ){
                $this->crud->denyAccess('create');
            }

            if( !backpack_user()->can('productos.editar') ){
                $this->crud->denyAccess('update');
            }

            if( !backpack_user()->can('productos.eliminar') ){
                $this->crud->denyAccess('delete');
            }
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
                'name' => 'codigo',
                'type' => 'text',
                'label' => 'Código'
            ],
            [
                'name' => 'descripcion',
                'type' => 'text',
                'label' => 'Descripción'
            ],
            [
                'name' => 'precio',
                'type' => 'closure',
                'label' => 'Precio',
                // Con rangos se muestra el precio base y que hay precios por grupo.
                'function' => fn (Producto $p) => e($p->precio) . ($p->rangosDePrecio() ? ' <small class="text-muted">+ por personas</small>' : ''),
                'escaped' => false,
            ],
            [
                'name' => 'existencia',
                'type' => 'text',
                'label' => 'Existencia'
            ],
            [
                'name' => 'tipo',
                'type' => 'text',
                'label' => 'Tipo'
            ],
            [
                'name' => 'sucursal_id',
                'type' => 'relationship',
                'label' => 'Sucursal',
                'attribute' => 'razon_social',
            ],
        ]);

        $this->crud->addFilter([ // dropdown filter
            'name' => 'tipo',
            'type' => 'dropdown',
            'label' => 'Tipo'
        ], [
            'tour' => 'Tour',
            'tour_paquete' => 'Paquete',
            'articulo' => 'Articulo / Producto',
        ], function ($value) { // if the filter is active
            $this->crud->addClause('where', 'tipo', $value);
        });

        $this->crud->enableExportButtons();
    }

    /**
     * Define what happens when the Create operation is loaded.
     *
     * @see https://backpackforlaravel.com/docs/crud-operation-create
     * @return void
     */
    protected function setupCreateOperation()
    {
        CRUD::setValidation(ProductoRequest::class);
        $this->crud->addFields([
            [
                'name' => 'codigo',
                'type' => 'text',
                'label' => 'Código',
                'hint'       => 'Codigo interno del producto', // helpful text, shows up after the input
                'attributes' => [
                    'placeholder' => 'Codigo interno del producto',
                    'class'       => 'form-control'
                ], // change the HTML attributes of your input
                'wrapper'   => [
                    'class'      => 'form-group col-md-4'
                ], // change the HTML attributes for the field wrapper - mostly for resizing fields
            ],
            [
                'name' => 'descripcion',
                'type' => 'text',
                'label' => 'Descripción',
                'hint'       => 'Descripcion del producto. Es lo que se imprime en el ticket', // helpful text, shows up after the input
                'attributes' => [
                    'placeholder' => 'Descripcion y/o nombre del producto',
                    'class'       => 'form-control'
                ], // change the HTML attributes of your input
                'wrapper'   => [
                    'class'      => 'form-group col-md-4'
                ], // change the HTML attributes for the field wrapper - mostly for resizing fields

            ],
            [
                'name' => 'visible_en_tienda',
                'type' => 'checkbox',
                'label' => 'Vender en la tienda en línea',
                'hint' => 'Si se marca, aparece en /comprar para que el público lo compre desde el sitio web. Requiere capacidad y duración. Las diferencias nunca se venden en línea.',
                'wrapper' => ['class' => 'form-group col-md-4'],
            ],
            [
                'name' => 'capacidad',
                'type' => 'number',
                'label' => 'Capacidad por horario',
                'hint' => 'Máximo de participantes que caben en una sesión, sumando todos los grupos.',
                'attributes' => ['placeholder' => 'Ej. 8', 'class' => 'form-control', 'min' => 1],
                'wrapper' => ['class' => 'form-group col-md-4'],
            ],
            [
                'name' => 'un_grupo_por_horario',
                'type' => 'checkbox',
                'label' => 'Un grupo por horario',
                'hint' => 'Para salas de escape: si una salida ya tiene gente, la tienda en línea no la vende a otro grupo y el punto de venta pide confirmación antes de juntarlos. Sin marcar, los grupos comparten la salida hasta llenar la capacidad. En un paquete cuenta la de cada recorrido.',
                'wrapper' => ['class' => 'form-group col-md-4'],
            ],
            [
                'name' => 'duracion_minutos',
                'type' => 'number',
                'label' => 'Duración (minutos)',
                'hint' => 'Cuánto dura el recorrido. En un paquete, la suma de los recorridos que incluye.',
                'attributes' => ['placeholder' => 'Ej. 25', 'class' => 'form-control', 'min' => 1],
                'wrapper' => ['class' => 'form-group col-md-4'],
            ],
            [
                'name' => 'precio',
                'type' => 'number',
                'label' => 'Precio del producto',
                'hint' => 'Precio por persona. Si capturas rangos por número de personas, este es el que se cobra cuando el grupo no cae en ninguno.',
                'attributes' => [
                    'placeholder' => 'Precio del producto',
                    'class'       => 'form-control',
                    'step'        => '0.01'
                ], // change the HTML attributes of your input
                'wrapper'   => [
                    'class'      => 'form-group col-md-4'
                ], // change the HTML attributes for the field wrapper - mostly for resizing fields
            ],
            [   // repeatable
                'name'  => 'precios_por_personas',
                'label' => 'Precio por número de personas (opcional)',
                'type'  => 'repeatable',
                'hint' => 'El rango en el que cae el grupo fija el precio de todas sus personas: con 1 a 3 a $350 y 4 a 6 a $250, un grupo de 5 paga 5 × $250. Deja "Hasta" vacío en el último rango para decir "en adelante". Si el grupo no cae en ningún rango se cobra el precio del producto. Aplica en el punto de venta y en la tienda en línea.',
                'fields' => [
                    [
                        'name' => 'desde',
                        'label' => 'Desde (personas)',
                        'type' => 'number',
                        'attributes' => ['min' => 1, 'step' => 1],
                        'wrapper' => ['class' => 'form-group col-md-4'],
                    ],
                    [
                        'name' => 'hasta',
                        'label' => 'Hasta (personas)',
                        'type' => 'number',
                        'attributes' => ['min' => 1, 'step' => 1, 'placeholder' => 'En adelante'],
                        'wrapper' => ['class' => 'form-group col-md-4'],
                    ],
                    [
                        'name' => 'precio',
                        'label' => 'Precio por persona',
                        'type' => 'number',
                        'attributes' => ['min' => 0, 'step' => '0.01'],
                        'prefix' => '$',
                        'wrapper' => ['class' => 'form-group col-md-4'],
                    ],
                ],
                'new_item_label'  => 'Añadir rango',
                'init_rows' => 0,
                'min_rows' => 0,
                'max_rows' => 10,
            ],
            [
                'name' => 'existencia',
                'type' => 'number',
                'label' => 'Existencia total del producto',
                'attributes' => [
                    'placeholder' => 'Existencia total del producto',
                    'class'       => 'form-control',
                    'step'        => '0.01'
                ], // change the HTML attributes of your input
                'wrapper'   => [
                    'class'      => 'form-group col-md-6'
                ], // change the HTML attributes for the field wrapper - mostly for resizing fields
            ],
            [
                'name' => 'tipo',
                'type' => 'enum',
                'label' => 'Tipo de producto',
                'attributes' => [
                    'placeholder' => 'Tipo de producto',
                    'class'       => 'form-control'
                ], // change the HTML attributes of your input
                'wrapper'   => [
                    'class'      => 'form-group col-md-6'
                ], // change the HTML attributes for the field wrapper - mostly for resizing fields
            ],
            [   // repeatable
                'name'  => 'tours',
                'label' => 'Agregar Tours al producto (Paqute de tours)',
                'type'  => 'repeatable',
                'fields' => [
                    [
                        'name'        => 'producto_id',
                        'label'       => "Tour",
                        'type'        => 'select2_from_array',
                        'options'     => Producto::query()
                            ->where('tipo','tour')
                            ->get()
                            ->pluck('descripcion','id')
                            ->toArray(),
                        'allows_null' => false,
                        'wrapper' => ['class' => 'form-group col-md-12'],
                    ]
                ],
                'new_item_label'  => 'Añadir',
                'init_rows' => 0,
                'min_rows' => 1,
                'max_rows' => 7,
            ],
            [
                'name' => 'sucursal_id',
                // Se propone la sucursal que se está viendo en el selector del header.
                'default' => \App\Support\SucursalActiva::id(),
                'type' => 'select2',
                'label' => 'Sucursal',
                'entity' => 'sucursal',
                'attribute' => 'razon_social',
                'model' => \App\Models\Sucursal::class,
                'attributes' => [
                    'placeholder' => 'Sucursal',
                    'class'       => 'form-control'
                ], // change the HTML attributes of your input
                'wrapper'   => [
                    'class'      => 'form-group col-md-12'
                ], // change the HTML attributes for the field wrapper - mostly for resizing fields
            ]
        ]);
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

    /**
     * Sirve tanto a /api/productos (con JWT, donde el scope global ya recorta por
     * sucursal) como a /api/public/productos, que el sitio web consume sin sesión.
     *
     * En el caso público el scope no filtra nada porque no hay usuario, así que la
     * sucursal es obligatoria: sin ella el sitio recibiría el catálogo de todas
     * las sucursales mezclado y podría vender una sala en la sucursal equivocada.
     */
    public function fetch(Request $request)
    {
        try{
            $tipo = $request->get('tipo');
            $sucursalId = $request->get('sucursal_id');

            if (! backpack_user() && ! $sucursalId) {
                throw new \Exception('Debes indicar la sucursal para consultar el catálogo');
            }

            $productos = Producto::query()
                ->FilterByType($tipo,$sucursalId)
                // Sin usuario es el sitio web: ahí no se venden las diferencias.
                ->when(! backpack_user(), fn ($q) => $q->whereNotIn('tipo', Producto::TIPOS_SOLO_MOSTRADOR))
                ->orderBy('descripcion','asc')
                ->get();

            return response()->json([
                'productos' => $productos,
                'qty' => $productos->count()
            ],200);
        }catch (\Exception $e){
            return response()->json(['error' => $e->getMessage()],500);
        }
    }
}
