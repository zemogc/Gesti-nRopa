<?php

namespace App\Http\Controllers\api;

use App\Http\Controllers\Controller;
use App\Http\Requests\ProductoRequest;
use App\Http\Resources\ProductoResource;
use App\Models\Categoria;
use App\Models\MovimientoStock;
use App\Models\Producto;
use App\Models\Proveedor;
use App\Services\InventarioService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class ProductosController extends Controller
{
    public function __construct(private readonly InventarioService $inventario) {}

    /**
     * Filtros opcionales: ?buscar= (nombre o SKU), ?categoria_id=, ?proveedor_id=, ?talla=, ?color=, ?stock_bajo=5, ?activo=1|0
     */
    public function index(Request $request): JsonResponse
    {
        $request->validate([
            'activo' => ['nullable', 'boolean'],
            'buscar' => ['nullable', 'string', 'max:100'], // ?buscar[]=x daba 500 (Array to string)
            'talla' => ['nullable', 'string'],
            'color' => ['nullable', 'string', 'max:30'],
            // "?stock_bajo=abc" se volvia 0 y el listado traia solo los agotados sin avisar
            'stock_bajo' => ['nullable', 'integer', 'min:0', 'max:2147483647'],
        ]);

        $productos = $this->consulta()
            ->when($request->filled('activo'), fn ($query) => $query->where('activo', $request->boolean('activo')))
            ->when($request->query('buscar'), fn ($query, $buscar) => $query->where(
                // El SKU y la talla se guardan en mayusculas (ver ProductoRequest)
                fn ($query) => $this->contiene($query, 'nombre', $buscar)->orWhere('sku', mb_strtoupper($buscar))
            ))
            ->when($request->query('talla'), fn ($query, $talla) => $query->where('talla', mb_strtoupper($talla)))
            // El color se guarda tal como se escribio ("Negro"): con where('color', ...) "?color=negro" no lo
            // encontraba en SQLite. LIKE sin comodines compara el texto completo sin distinguir mayusculas
            ->when($request->query('color'), fn ($query, $color) => $query->whereRaw(
                "{$query->getGrammar()->wrap('color')} like ? escape '!'",
                [str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $color)]
            ))
            ->when($request->query('categoria_id'), fn ($query, $categoria) => $query->where('categoria_id', $categoria))
            ->when($request->query('proveedor_id'), fn ($query, $proveedor) => $query->where('proveedor_id', $proveedor))
            ->when($request->filled('stock_bajo'), fn ($query) => $query->stockBajo($request->integer('stock_bajo')));

        return $this->listar($request, $productos, 'productos', ProductoResource::class);
    }

    public function store(ProductoRequest $request): JsonResponse
    {
        $producto = DB::transaction(function () use ($request) {
            $producto = Producto::create($request->validated());
            $this->inventario->registrar($producto, MovimientoStock::INICIAL, $producto->stock);

            return $producto;
        });

        return response()->json(['producto' => new ProductoResource($producto->load('categoria', 'proveedor'))], 201);
    }

    public function show(Producto $producto): JsonResponse
    {
        return response()->json([
            'producto' => new ProductoResource($producto->load('categoria', 'proveedor')),
            'categorias' => Categoria::orderBy('nombre')->get(),
            'proveedores' => Proveedor::orderBy('nombre')->get(),
        ]);
    }

    public function update(ProductoRequest $request, Producto $producto): JsonResponse
    {
        DB::transaction(function () use ($request, $producto) {
            // Se relee con bloqueo, como al vender o reabastecer: el modelo del route binding puede
            // estar desactualizado (una venta entre su carga y este punto) y el ajuste se calculaba
            // contra un stock que ya no existia, descuadrando el saldo del kardex
            $producto->setRawAttributes(Producto::lockForUpdate()->findOrFail($producto->getKey())->getAttributes(), true);
            $stockAnterior = $producto->stock;
            $producto->update($request->validated());

            // Un cambio directo del stock queda registrado como ajuste manual
            $this->inventario->registrar($producto, MovimientoStock::AJUSTE, $producto->stock - $stockAnterior);
        });

        return response()->json(['producto' => new ProductoResource($producto->load('categoria', 'proveedor'))]);
    }

    /**
     * Suma unidades al stock (ingreso de mercancia). Opcionalmente registra el proveedor y una nota.
     */
    public function reabastecer(Request $request, Producto $producto): JsonResponse
    {
        $datos = $request->validate([
            'cantidad' => ['required', 'integer', 'min:1', 'max:100000'],
            'proveedor_id' => ['nullable', 'integer', 'exists:proveedores,id'],
            'nota' => ['nullable', 'string', 'max:255'],
        ]);

        DB::transaction(fn () => $this->inventario->reabastecer(
            $producto,
            $datos['cantidad'],
            $datos['proveedor_id'] ?? null,
            $datos['nota'] ?? null,
        ));

        return response()->json(['producto' => new ProductoResource($producto->load('categoria', 'proveedor'))]);
    }

    /**
     * Historial de cambios de stock del producto, del mas reciente al mas antiguo. Filtro opcional: ?tipo=
     */
    public function movimientos(Request $request, Producto $producto): JsonResponse
    {
        $request->validate(['tipo' => ['nullable', Rule::in(MovimientoStock::TIPOS)]]);

        $movimientos = $producto->movimientos()
            ->with('proveedor:id,nombre', 'usuario:id,name')
            ->when($request->query('tipo'), fn ($query, $tipo) => $query->where('tipo', $tipo))
            ->latest()
            ->latest('id');

        return $this->listar($request, $movimientos, 'movimientos');
    }

    public function destroy(Producto $producto): JsonResponse
    {
        // La llave foranea borra en cascada: se impide para no perder el historial de ventas.
        // Se comprueba y se borra con el producto bloqueado, el mismo bloqueo que toma una venta
        // (VentaService): sin el, una venta confirmada entre la comprobacion y el DELETE se
        // borraria en cascada junto con su kardex. Con el, la venta espera y luego no encuentra
        // el producto, o el borrado espera a la venta y la ve.
        $borrado = DB::transaction(function () use ($producto) {
            $producto = Producto::lockForUpdate()->findOrFail($producto->getKey());

            if ($producto->ventas()->exists()) {
                return false;
            }

            return $producto->delete();
        });

        if (! $borrado) {
            return response()->json([
                'message' => 'No se puede eliminar el producto porque tiene ventas registradas. Puedes desactivarlo con "activo": false.',
            ], 409);
        }

        return response()->json([
            'success' => true,
            'productos' => ProductoResource::collection($this->consulta()->get()),
        ]);
    }

    private function consulta(): Builder
    {
        return Producto::with('categoria', 'proveedor')->orderBy('nombre');
    }
}
