<?php

namespace Tests\Feature;

use App\Support\Identidad;
use App\Support\ResolucionServinte;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Pruebas de la regla que decide a que atencion de SERVINTE pertenece una
 * muestra de microbiologia.
 *
 * Importa que esto quede probado porque con el extracto que hay hoy
 * (1-16 de octubre de 2026) el resolvedor devuelve cero: las fechas de
 * epidemiologia van de junio de 2025 a julio de 2026 y no se solapan. Sin
 * estas pruebas no habria forma de distinguir "no resuelve porque falta el
 * extracto correcto" de "no resuelve porque esta roto".
 *
 * Aqui se siembran episodios a mano, asi que no dependen de ningun cargue.
 */
class ResolucionServinteTest extends TestCase
{
    private const CORTE = '2026-10-16';

    /**
     * Solo se crean las tablas que estas pruebas necesitan, en lugar de usar
     * RefreshDatabase.
     *
     * No es por gusto: la migracion
     * 2025_08_19_141710_remove_unico_from_plantillas_observaciones_table hace
     * dropColumn('unico') sin quitar antes el indice unico que la creo. MySQL
     * quita el indice solo, sqlite no, asi que migrate:fresh falla sobre la
     * base en memoria y con ella cualquier prueba que use RefreshDatabase.
     * Mientras eso no se corrija, migrar solo lo necesario mantiene estas
     * pruebas verdes y rapidas.
     *
     * El setUp es idempotente a proposito, para que estas pruebas corran
     * igual sobre la base sqlite en memoria (que nace vacia en cada prueba)
     * y sobre una base MySQL de pruebas, que es el motor que usa de verdad
     * la aplicacion. Correrlas en MySQL es lo que confirma que la decision
     * no depende del motor:
     *
     *   mysql> CREATE DATABASE proahuv_test;
     *   DB_CONNECTION=mysql DB_DATABASE=proahuv_test php vendor/bin/phpunit
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->artisan('migrate', [
            '--path' => [
                'database/migrations/2026_10_22_000001_create_servintec_tables.php',
                'database/migrations/2026_10_22_000002_create_servintec_episodios_table.php',
            ],
        ])->assertSuccessful();

        // Borrar la carga arrastra los episodios por la llave foranea.
        DB::table('servintec_episodios')->delete();
        DB::table('servintec_cargas')->delete();

        DB::table('servintec_cargas')->insert([
            'id'          => 1,
            'archivo'     => 'prueba.xlsx',
            'estado'      => 'completada',
            'corte_desde' => '2026-10-01',
            'corte_hasta' => self::CORTE,
            'created_at'  => now(),
            'updated_at'  => now(),
        ]);
    }

    /** Siembra un episodio con su ventana de actividad. */
    private function episodio(
        string $episodio,
        string $documento,
        string $historia,
        ?string $desde,
        ?string $hasta,
        bool $abierto = false,
        ?string $servicio = null,
    ): void {
        DB::table('servintec_episodios')->insert([
            'carga_id'         => 1,
            'episodio'         => $episodio,
            'documento_norm'   => Identidad::documento($documento),
            'historia'         => $historia,
            'fecha_desde'      => $desde,
            'fecha_hasta'      => $hasta,
            'abierto_al_corte' => $abierto,
            'servicio_actual'  => $servicio,
            'created_at'       => now(),
            'updated_at'       => now(),
        ]);
    }

    // ── identidad ───────────────────────────────────────────────────────

    public function test_recupera_la_historia_clinica_solo_con_el_documento(): void
    {
        $this->episodio('5000001', '1130625874', '2883824', '2026-10-01', '2026-10-05');

        $id = (new ResolucionServinte())->identidad('1130625874');

        $this->assertNotNull($id);
        $this->assertSame('2883824', $id['historia']);
        $this->assertFalse($id['ambiguo']);
    }

    public function test_la_identidad_no_necesita_fecha_de_toma(): void
    {
        $this->episodio('5000001', '1130625874', '2883824', '2026-10-01', '2026-10-05');

        $r = new ResolucionServinte();

        // El anclaje falla por falta de fecha...
        $this->assertSame('sin_fecha', $r->anclar('1130625874', null)['motivo']);

        // ...pero la historia clinica se recupera igual.
        $this->assertSame('2883824', $r->identidad('1130625874')['historia']);
    }

    public function test_un_documento_con_dos_historias_queda_ambiguo_y_no_elige(): void
    {
        $this->episodio('5000001', '31396915', '2680375', '2026-10-01', '2026-10-02');
        $this->episodio('5000002', '31396915', '3125330', '2026-10-10', '2026-10-11');

        $id = (new ResolucionServinte())->identidad('31396915');

        $this->assertTrue($id['ambiguo']);
        $this->assertNull($id['historia'], 'con dos historias no debe elegir ninguna');
        $this->assertEqualsCanonicalizing(['2680375', '3125330'], $id['historias']);
    }

    // ── anclaje por fecha ───────────────────────────────────────────────

    public function test_la_fecha_dentro_de_la_ventana_resuelve_de_forma_exacta(): void
    {
        $this->episodio('5000001', '1130625874', '2883824', '2026-10-01', '2026-10-05', servicio: 'UCI 2');

        foreach (['2026-10-01', '2026-10-03', '2026-10-05'] as $fecha) {
            $res = (new ResolucionServinte())->anclar('1130625874', $fecha);

            $this->assertSame('resuelto', $res['estado'], "fallo con {$fecha}");
            $this->assertSame('exacta', $res['confianza']);
            $this->assertSame('5000001', $res['episodio']);
            $this->assertSame(0, $res['dias']);
        }
    }

    public function test_elige_la_atencion_correcta_cuando_hay_varias(): void
    {
        $this->episodio('5000001', '1002718738', '3100001', '2026-10-01', '2026-10-02');
        $this->episodio('5000002', '1002718738', '3100001', '2026-10-06', '2026-10-07');
        $this->episodio('5000003', '1002718738', '3100001', '2026-10-14', '2026-10-15');

        $r = new ResolucionServinte();

        $esperado = [
            '2026-10-01' => '5000001',
            '2026-10-07' => '5000002',
            '2026-10-14' => '5000003',
        ];

        foreach ($esperado as $fecha => $episodio) {
            $res = $r->anclar('1002718738', $fecha);

            $this->assertSame('resuelto', $res['estado'], "fallo con {$fecha}");
            $this->assertSame($episodio, $res['episodio'], "eligio mal con {$fecha}");
        }
    }

    public function test_acepta_la_atencion_anterior_dentro_de_la_tolerancia(): void
    {
        $this->episodio('5000001', '1130625874', '2883824', '2026-10-01', '2026-10-05');

        $r = new ResolucionServinte();

        $res = $r->anclar('1130625874', '2026-10-08');   // 3 dias despues
        $this->assertSame('resuelto', $res['estado']);
        $this->assertSame('aproximada', $res['confianza'], 'debe quedar marcado como aproximado');
        $this->assertSame(3, $res['dias']);

        // El borde exacto todavia se acepta.
        $borde = date('Y-m-d', strtotime('2026-10-05') + ResolucionServinte::DIAS_TOLERANCIA * 86400);
        $this->assertSame('aproximada', $r->anclar('1130625874', $borde)['confianza']);
    }

    public function test_rechaza_la_atencion_anterior_pasada_la_tolerancia(): void
    {
        $this->episodio('5000001', '1130625874', '2883824', '2026-10-01', '2026-10-05');

        $pasado = date('Y-m-d', strtotime('2026-10-05') + (ResolucionServinte::DIAS_TOLERANCIA + 1) * 86400);
        $res = (new ResolucionServinte())->anclar('1130625874', $pasado);

        $this->assertSame('pendiente', $res['estado']);
        $this->assertSame('previo_lejano', $res['motivo']);
        $this->assertNull($res['episodio'], 'no debe atribuir la muestra a una atencion lejana');
    }

    public function test_no_usa_atenciones_posteriores_a_la_muestra(): void
    {
        // Este es el caso masivo con el extracto actual: el paciente si esta
        // en Servinte, pero sus atenciones son de despues de la muestra.
        $this->episodio('5000001', '1130625874', '2883824', '2026-10-13', '2026-10-15');

        $res = (new ResolucionServinte())->anclar('1130625874', '2025-09-10');

        $this->assertSame('pendiente', $res['estado']);
        $this->assertSame('solo_posterior', $res['motivo']);
        $this->assertNull($res['episodio']);
    }

    public function test_varias_atenciones_abiertas_el_mismo_dia_quedan_para_revision(): void
    {
        $this->episodio('5000001', '1130625874', '2883824', '2026-10-01', '2026-10-10');
        $this->episodio('5000002', '1130625874', '2883824', '2026-10-05', '2026-10-12');

        $res = (new ResolucionServinte())->anclar('1130625874', '2026-10-07');

        $this->assertSame('ambiguo', $res['estado']);
        $this->assertSame('varios_episodios', $res['motivo']);
        $this->assertNull($res['episodio'], 'lo debe decidir una persona, no el programa');
        $this->assertSame(2, $res['n_candidatos']);
    }

    public function test_un_episodio_abierto_sigue_vigente_hasta_la_fecha_de_corte(): void
    {
        // Ultimo movimiento sin fecha de salida: el paciente seguia internado
        // cuando se extrajo la informacion.
        $this->episodio('5000001', '1130625874', '2883824', '2026-10-02', '2026-10-04',
            abierto: true, servicio: 'UCI 2');

        $res = (new ResolucionServinte())->anclar('1130625874', self::CORTE);

        $this->assertSame('resuelto', $res['estado']);
        $this->assertSame('exacta', $res['confianza'],
            'la ventana de un episodio abierto se extiende hasta el corte');
    }

    // ── documentos que no se deben usar ─────────────────────────────────

    public function test_normaliza_el_documento_antes_de_buscar(): void
    {
        $this->episodio('5000001', '1130625874', '2883824', '2026-10-01', '2026-10-05');

        $r = new ResolucionServinte();

        // Las tres formas en que el mismo documento puede venir digitado.
        foreach (['1.130.625.874', ' 1130625874 ', '0001130625874'] as $variante) {
            $res = $r->anclar($variante, '2026-10-03');

            $this->assertSame('resuelto', $res['estado'], "fallo con '{$variante}'");
            $this->assertSame('5000001', $res['episodio']);
        }
    }

    public function test_rechaza_documentos_que_generarian_falsos_positivos(): void
    {
        $this->episodio('5000001', '1130625874', '2883824', '2026-10-01', '2026-10-05');

        $r = new ResolucionServinte();

        $this->assertSame('sin_documento', $r->anclar('', '2026-10-03')['motivo']);
        $this->assertSame('sin_documento', $r->anclar(null, '2026-10-03')['motivo']);
        $this->assertSame('documento_corto', $r->anclar('123', '2026-10-03')['motivo']);
        $this->assertSame('documento_corto', $r->anclar('0', '2026-10-03')['motivo']);
        $this->assertSame('fuera_de_extracto', $r->anclar('99999999999', '2026-10-03')['motivo']);
    }

    public function test_cada_motivo_de_pendiente_tiene_explicacion_para_el_usuario(): void
    {
        $motivos = ['sin_documento', 'documento_corto', 'fuera_de_extracto', 'sin_fecha',
                    'solo_posterior', 'previo_lejano', 'varios_episodios', 'episodio_sin_fecha'];

        foreach ($motivos as $motivo) {
            $texto = ResolucionServinte::explicacion($motivo);

            $this->assertNotSame('Sin resolver.', $texto,
                "el motivo '{$motivo}' no tiene explicacion y saldria en blanco en la pagina");
            $this->assertStringEndsWith('.', $texto);
        }
    }

    public function test_sin_extracto_cargado_lo_dice_en_vez_de_fallar(): void
    {
        DB::table('servintec_cargas')->delete();

        $r = new ResolucionServinte();

        $this->assertFalse($r->hayExtracto());
        $this->assertNull($r->corte());
    }
}
