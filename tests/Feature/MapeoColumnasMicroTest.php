<?php

namespace Tests\Feature;

use App\Http\Controllers\SeguimientoMicrobiologicoController;
use ReflectionClass;
use Tests\TestCase;

/**
 * Pruebas del mapeo de columnas del Excel de microbiologia.
 *
 * Aqui vivia el error que vaciaba la historia clinica en la cabecera:
 *
 *   1. La columna 4 del archivo de Epicenter es el codigo interno del
 *      laboratorio, pero se mapeaba al campo id_historia.
 *   2. La plantilla que el propio repositorio le entrega al laboratorio
 *      (plantillas_importacion/PLANTILLA_epidemiologia.txt) titula esa
 *      columna "Codigo paciente (HC)", un encabezado que NO estaba en
 *      MAPA_EPI. Resultado: con un archivo hecho desde la plantilla oficial
 *      el campo llegaba en null y el upsert del paciente lo BORRABA.
 *
 * Estas pruebas no tocan la base de datos: ejercitan los metodos de mapeo
 * directamente, que es donde se decide a que campo va cada columna.
 */
class MapeoColumnasMicroTest extends TestCase
{
    private SeguimientoMicrobiologicoController $controlador;
    private ReflectionClass $reflejo;

    protected function setUp(): void
    {
        parent::setUp();

        $this->controlador = new SeguimientoMicrobiologicoController();
        $this->reflejo = new ReflectionClass(SeguimientoMicrobiologicoController::class);
    }

    /** Llama a un metodo privado del controlador. */
    private function invocar(string $metodo, array $args = []): mixed
    {
        $m = $this->reflejo->getMethod($metodo);
        $m->setAccessible(true);

        return $m->invokeArgs($this->controlador, $args);
    }

    private function constante(string $nombre): array
    {
        return $this->reflejo->getConstant($nombre);
    }

    /** Encabezados exactos de la plantilla oficial del repositorio. */
    private function encabezadoPlantillaOficial(): array
    {
        $ruta = base_path('plantillas_importacion/PLANTILLA_epidemiologia.txt');

        $this->assertFileExists($ruta, 'la plantilla oficial desaparecio del repositorio');

        $primeraLinea = strtok((string) file_get_contents($ruta), "\r\n");

        return explode("\t", (string) $primeraLinea);
    }

    // ── el encabezado de la plantilla oficial ───────────────────────────

    public function test_el_encabezado_de_la_plantilla_oficial_se_reconoce(): void
    {
        $encabezado = $this->encabezadoPlantillaOficial();
        $mapa = $this->invocar('mapaColumnas', [$encabezado]);

        // Esto es lo que fallaba: "Codigo paciente (HC)" no estaba en MAPA_EPI
        // y la columna se perdia por completo.
        $this->assertArrayHasKey('codigo_lis', $mapa,
            'la columna del codigo del laboratorio de la plantilla oficial no se reconoce; '
            .'un archivo hecho con la plantilla dejaria el campo vacio');

        $this->assertSame(4, $mapa['codigo_lis'],
            'el codigo del laboratorio debe salir de la columna 5 de la plantilla (indice 4)');

        // Y no debe haber quedado apuntando al campo de historia clinica.
        $this->assertArrayNotHasKey('id_historia', $mapa,
            'la plantilla oficial no trae historia clinica del hospital: '
            .'si aparece aqui es que se esta tomando el codigo del laboratorio por historia');
    }

    public function test_la_plantilla_oficial_mapea_el_documento_del_paciente(): void
    {
        $mapa = $this->invocar('mapaColumnas', [$this->encabezadoPlantillaOficial()]);

        // Sin esta columna el importador se cae al layout por posiciones fijas.
        $this->assertArrayHasKey('identificador_unico', $mapa);
        $this->assertSame(1, $mapa['identificador_unico']);
    }

    // ── los alias del codigo del laboratorio ────────────────────────────

    /**
     * Todas las formas en que Epicenter titula la columna del codigo interno
     * deben ir a codigo_lis, por mas que el titulo mencione "HC" o "historia".
     */
    public function test_todos_los_alias_del_codigo_del_laboratorio_van_a_codigo_lis(): void
    {
        $titulos = [
            'Codigo paciente (HC)',
            'Codigo paciente - Historia clinica',
            'CODIGO DEL PACIENTE',
            'Código del paciente',
            'Codigo paciente',
        ];

        foreach ($titulos as $titulo) {
            $mapa = $this->invocar('mapaColumnas', [['Documento', $titulo]]);

            $this->assertSame(['identificador_unico' => 0, 'codigo_lis' => 1], $mapa,
                "el titulo '{$titulo}' no se mapeo al codigo del laboratorio");
        }
    }

    /**
     * El unico alias que si es historia clinica real debe seguir llegando a
     * id_historia: es la unica via por la que una historia de verdad puede
     * entrar desde un archivo de microbiologia.
     */
    public function test_la_columna_historia_clinica_si_llega_a_id_historia(): void
    {
        $mapa = $this->invocar('mapaColumnas', [['Documento', 'Historia clinica']]);

        $this->assertSame(['identificador_unico' => 0, 'id_historia' => 1], $mapa);
    }

    public function test_un_archivo_con_las_dos_columnas_llena_los_dos_campos(): void
    {
        $mapa = $this->invocar('mapaColumnas', [
            ['Documento', 'Codigo paciente (HC)', 'Historia clinica'],
        ]);

        $this->assertSame([
            'identificador_unico' => 0,
            'codigo_lis'          => 1,
            'id_historia'         => 2,
        ], $mapa, 'los dos conceptos deben poder convivir en el mismo archivo');
    }

    // ── el layout por posiciones (archivos sin encabezado) ──────────────

    public function test_sin_encabezados_la_columna_4_es_el_codigo_del_laboratorio(): void
    {
        $posiciones = $this->constante('POSICIONES_EPI');

        $this->assertSame(4, $posiciones['codigo_lis'],
            'la columna 4 del archivo de micro es el codigo del laboratorio');

        $this->assertNull($posiciones['id_historia'],
            'el archivo de micro no trae columna fija con la historia clinica del hospital');
    }

    public function test_sin_encabezados_la_fila_no_llena_la_historia_clinica(): void
    {
        $fila = $this->invocar('filaAsociativa', [
            // 0 nombre, 1 documento, 2 nacimiento, 3 sexo, 4 codigo del LIS
            ['PEREZ JUAN', '1130625874', '1980-01-01', 'M', '130490', 'SANGRE'],
            [],                                   // sin mapa de encabezados
            $this->constante('POSICIONES_EPI'),
        ]);

        $this->assertSame('130490', $fila['codigo_lis']);
        $this->assertNull($fila['id_historia'],
            'por esta ruta NO debe entrar nada al campo de historia clinica');
    }

    /**
     * Antes, un campo declarado solo en el mapa por nombre nunca se
     * materializaba, porque filaAsociativa itera sobre las claves de
     * POSICIONES_EPI. Con 'id_historia' => null la clave existe siempre.
     */
    public function test_con_encabezados_se_recoge_la_historia_aunque_no_tenga_columna_fija(): void
    {
        $fila = $this->invocar('filaAsociativa', [
            ['1130625874', '130490', '2883824'],
            ['identificador_unico' => 0, 'codigo_lis' => 1, 'id_historia' => 2],
            $this->constante('POSICIONES_EPI'),
        ]);

        $this->assertSame('130490', $fila['codigo_lis']);
        $this->assertSame('2883824', $fila['id_historia'],
            'la historia clinica debe recogerse aunque no tenga posicion fija');
    }

    public function test_la_fila_siempre_devuelve_las_dos_claves(): void
    {
        // Un archivo con encabezados que no trae ninguna de las dos columnas:
        // las claves deben existir igual (en null) para que el codigo de mas
        // abajo no lea un indice inexistente.
        $fila = $this->invocar('filaAsociativa', [
            ['1130625874'],
            ['identificador_unico' => 0],
            $this->constante('POSICIONES_EPI'),
        ]);

        $this->assertArrayHasKey('codigo_lis', $fila);
        $this->assertArrayHasKey('id_historia', $fila);
        $this->assertNull($fila['codigo_lis']);
        $this->assertNull($fila['id_historia']);
    }

    // ── el rotulo de los avisos ─────────────────────────────────────────

    public function test_el_aviso_rotula_el_codigo_del_laboratorio_como_lis(): void
    {
        $etiqueta = $this->invocar('etiquetaPaciente', [
            'PEREZ JUAN', '1130625874', null, '130490',
        ]);

        $this->assertStringContainsString('LIS 130490', $etiqueta);
        $this->assertStringNotContainsString('HC 130490', $etiqueta,
            'el codigo del laboratorio no se puede rotular como historia clinica');
    }

    public function test_el_aviso_rotula_la_historia_real_como_hc(): void
    {
        // Es el caso del archivo de PROA, que si trae la historia del hospital.
        $etiqueta = $this->invocar('etiquetaPaciente', [
            'PEREZ JUAN', '1130625874', '2883824',
        ]);

        $this->assertStringContainsString('HC 2883824', $etiqueta);
        $this->assertStringNotContainsString('LIS', $etiqueta);
    }

    public function test_el_aviso_muestra_los_dos_cuando_existen(): void
    {
        $etiqueta = $this->invocar('etiquetaPaciente', [
            'PEREZ JUAN', '1130625874', '2883824', '130490',
        ]);

        $this->assertStringContainsString('ID 1130625874', $etiqueta);
        $this->assertStringContainsString('HC 2883824', $etiqueta);
        $this->assertStringContainsString('LIS 130490', $etiqueta);
    }
}
