<?php

namespace Tests\Feature;

use App\Models\IndicadorCapacidad;
use App\Models\IndicadorCierre;
use App\Models\IndicadorMensual;
use App\Models\IndicadorRegla;
use App\Models\IndicadorSala;
use App\Models\User;
use App\Support\Estandarizador;
use App\Support\Indicadores;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Módulo de indicadores: días cama, días dispositivo e infecciones por sala.
 *
 * Como en las demás pruebas de la app, se migra solo lo necesario. La tabla de
 * seguimiento microbiológico se crea con las columnas que lee el conteo.
 */
class IndicadoresTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->artisan('migrate', [
            '--path' => [
                'database/migrations/0001_01_01_000000_create_users_table.php',
                'database/migrations/2026_09_23_000002_create_equivalencias_table.php',
                'database/migrations/2026_12_17_000001_create_indicadores_tables.php',
            ],
        ])->assertSuccessful();

        if (! Schema::hasColumn('users', 'rol')) {
            Schema::table('users', fn (Blueprint $t) => $t->string('rol', 30)->nullable());
        }

        if (! Schema::hasTable('seguimiento_microbiologico')) {
            Schema::create('seguimiento_microbiologico', function (Blueprint $t) {
                $t->id();
                $t->unsignedBigInteger('caso_id')->nullable();
                $t->string('ubicacion', 150)->nullable();
                $t->string('sitio', 255)->nullable();
                $t->string('tipo', 5)->nullable();
                $t->string('clasificacion', 5)->nullable();
                $t->string('clasificacion_texto', 100)->nullable();
                $t->dateTime('fecha_toma_muestra')->nullable();
                $t->date('fecha_dx_infeccion')->nullable();
                $t->timestamps();
            });
        }

        DB::table('seguimiento_microbiologico')->delete();
        Estandarizador::olvidarCache();
    }

    private function sala(string $nombre): IndicadorSala
    {
        return IndicadorSala::where('nombre', $nombre)->firstOrFail();
    }

    private function muestra(array $datos): void
    {
        DB::table('seguimiento_microbiologico')->insert($datos + [
            'tipo' => '1', 'clasificacion' => '3', 'clasificacion_texto' => 'Infección',
            'fecha_toma_muestra' => '2026-01-15 08:00:00',
        ]);
    }

    private function entrar(bool $admin = false): User
    {
        $id = DB::table('users')->insertGetId([
            'name' => 'Prueba', 'email' => uniqid() . '@example.test', 'password' => 'x',
            'rol' => $admin ? User::ROL_ADMIN : User::ROL_BASICO,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $usuario = User::find($id);
        $this->actingAs($usuario);

        return $usuario;
    }

    public function test_la_migracion_siembra_salas_camas_y_grupos(): void
    {
        $this->assertSame(40, IndicadorSala::where('sede', 'Cali')->count());
        $this->assertSame(15, IndicadorSala::where('sede', 'Cartago')->count());

        $uci2 = $this->sala('UCI 2');
        $this->assertTrue($uci2->enGrupo('uci_adulto'));
        $this->assertFalse($this->sala('Admisión Partos')->usa_dispositivos);
        $this->assertSame(10, Indicadores::camasVigentes($uci2->capacidades, '2026-01-31'));
    }

    public function test_dias_disponibles_reparte_un_cambio_de_camas_a_mitad_de_mes(): void
    {
        $sala = IndicadorSala::create(['nombre' => 'Sala nueva', 'sede' => 'Cali', 'orden' => 99, 'grupos' => []]);
        IndicadorCapacidad::create(['sala_id' => $sala->id, 'camas' => 10, 'vigente_desde' => '2026-01-01']);
        IndicadorCapacidad::create(['sala_id' => $sala->id, 'camas' => 12, 'vigente_desde' => '2026-04-16']);

        $v = $sala->fresh()->capacidades;

        // Abril: 15 días con 10 camas y 15 con 12.
        $this->assertSame(15 * 10 + 15 * 12, Indicadores::diasDisponibles($v, 2026, 4));
        $this->assertSame(31 * 10, Indicadores::diasDisponibles($v, 2026, 1));
        $this->assertNull(Indicadores::diasDisponibles($v, 2025, 12));
    }

    public function test_tasas_ocupacion_y_totales_de_grupo(): void
    {
        $uci2 = $this->sala('UCI 2');
        $uci3 = $this->sala('UCI 3');

        // Enero de la hoja: UCI 2 con 278 de 310 y 222 días urinario.
        IndicadorMensual::create(['sala_id' => $uci2->id, 'anio' => 2026, 'mes' => 1,
            'dias_cama_ocupada' => 278, 'dias_cama_disponible' => 310, 'dias_urinario' => 222,
            'dias_picc' => 22, 'dias_cvc' => 237]);
        // UCI 3 sin disponibles digitados: se calculan con las camas (10 × 31).
        IndicadorMensual::create(['sala_id' => $uci3->id, 'anio' => 2026, 'mes' => 1, 'dias_cama_ocupada' => 300]);

        $this->muestra(['ubicacion' => 'UCI 2', 'sitio' => '25. Infeccion Sintomática del Tracto Urinario con Sonda']);
        $this->muestra(['ubicacion' => 'UCI 2', 'clasificacion' => '5', 'clasificacion_texto' => 'Infección sin Mios']);
        $this->muestra(['ubicacion' => 'UCI 2', 'clasificacion' => '1', 'clasificacion_texto' => 'Colonización Intrahospitalaria']);

        $mensual = (new Indicadores())->mensual('Cali', 2026);
        $r = Indicadores::resumen($mensual, [1]);
        $fila = $r['filas'][$uci2->id];

        $this->assertSame(2, $fila['n']);
        $this->assertSame(1, $fila['nu']);
        $this->assertEqualsWithDelta(278 / 310, $fila['ocupacion'], 1e-9);
        $this->assertEqualsWithDelta(2 / 278 * 1000, $fila['tasa'], 1e-9);
        $this->assertEqualsWithDelta(1 / 222 * 1000, $fila['tasa_u'], 1e-9);
        $this->assertSame(259, $fila['g']);

        $this->assertSame(310, $r['filas'][$uci3->id]['d']);
        $uciAdulto = $r['grupos']['uci_adulto'];
        $this->assertSame(578, $uciAdulto['o']);
        $this->assertSame(620, $uciAdulto['d']);
        $this->assertSame(2, $uciAdulto['n']);
    }

    public function test_cuenta_por_codigo_cuando_falta_el_texto_y_respeta_las_reglas(): void
    {
        $uci2 = $this->sala('UCI 2');

        // Sin texto calculado: tipo 1 + clasificación 3 es «Infección».
        $this->muestra(['ubicacion' => 'UCI 2 HUV', 'clasificacion_texto' => null, 'caso_id' => 7]);
        $this->muestra(['ubicacion' => 'UCI 2', 'caso_id' => 7, 'fecha_toma_muestra' => '2026-01-20']);
        // Polimicrobiano no cuenta con las reglas de la hoja.
        $this->muestra(['ubicacion' => 'UCI 2', 'clasificacion' => '6', 'clasificacion_texto' => 'Infección Polimicrobiano']);

        $inf = (new Indicadores())->infecciones(2026);
        $this->assertSame(2, $inf['salas'][$uci2->id][1]['n']);

        IndicadorRegla::guardar('unidad', 'caso');
        IndicadorRegla::guardar('clasificaciones', ['Infección', 'Infección sin Mios', 'Infección Polimicrobiano']);
        $inf = (new Indicadores())->infecciones(2026);
        $this->assertSame(2, $inf['salas'][$uci2->id][1]['n'], 'el caso 7 cuenta una vez y se suma el polimicrobiano');
    }

    public function test_servicios_sin_sala_quedan_aparte_y_generan_alerta(): void
    {
        $this->muestra(['ubicacion' => 'Consulta Externa']);
        $this->muestra(['ubicacion' => null]);

        $calc = new Indicadores();
        $inf = $calc->infecciones(2026);

        $this->assertSame([1 => 1], $inf['sin_sala']['Consulta Externa']);
        $this->assertSame([1 => 1], $inf['sin_sala']['(sin servicio)']);

        $alertas = $calc->alertas(2026, [1], $calc->mensual('Cali', 2026));
        $this->assertContains('Servicio sin sala', array_column($alertas, 'tipo'));
    }

    public function test_guardar_captura_y_cerrar_el_mes(): void
    {
        $this->entrar();
        $uci2 = $this->sala('UCI 2');

        $this->post(route('indicadores.captura.guardar'), [
            'sede' => 'Cali', 'anio' => 2026, 'mes' => 2,
            'filas' => [$uci2->id => ['dias_cama_ocupada' => '250', 'dias_cama_disponible' => '', 'dias_urinario' => '190']],
        ])->assertRedirect()->assertSessionHas('success');

        $r = IndicadorMensual::where(['sala_id' => $uci2->id, 'anio' => 2026, 'mes' => 2])->firstOrFail();
        $this->assertSame(250, $r->dias_cama_ocupada);
        $this->assertNull($r->dias_cama_disponible);
        $this->assertSame('manual', $r->fuente);

        $this->post(route('indicadores.cerrar'), ['sede' => 'Cali', 'anio' => 2026, 'mes' => 2])->assertRedirect();
        $this->assertTrue(IndicadorCierre::estaCerrado('Cali', 2026, 2));

        $this->post(route('indicadores.captura.guardar'), [
            'sede' => 'Cali', 'anio' => 2026, 'mes' => 2,
            'filas' => [$uci2->id => ['dias_cama_ocupada' => '1']],
        ])->assertSessionHas('error');
        $this->assertSame(250, $r->fresh()->dias_cama_ocupada);

        // Reabrir es de administradores.
        $this->delete(route('indicadores.reabrir'), ['sede' => 'Cali', 'anio' => 2026, 'mes' => 2])->assertForbidden();
    }

    public function test_la_captura_rechaza_negativos(): void
    {
        $this->entrar();
        $uci2 = $this->sala('UCI 2');

        $this->post(route('indicadores.captura.guardar'), [
            'sede' => 'Cali', 'anio' => 2026, 'mes' => 3,
            'filas' => [$uci2->id => ['dias_cama_ocupada' => '-5']],
        ])->assertSessionHasErrors();

        $this->assertSame(0, IndicadorMensual::count());
    }

    public function test_configurar_un_servicio_hacia_una_sala(): void
    {
        $this->entrar(admin: true);
        $quemados = $this->sala('Unidad de Quemados (UCI)');
        $this->muestra(['ubicacion' => 'Quemados']);

        $this->post(route('indicadores.servicios'), [
            'servicios' => [['servicio' => 'Quemados', 'sala_id' => $quemados->id]],
        ])->assertRedirect();

        $this->assertSame(1, (new Indicadores())->infecciones(2026)['salas'][$quemados->id][1]['n']);
    }
}
