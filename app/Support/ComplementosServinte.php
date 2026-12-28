<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Usa el extracto de SERVINTE como proveedor de los datos complementarios del
 * paciente: los escribe en el maestro de pacientes y, desde ahi, en las
 * muestras y los casos del paciente.
 *
 * QUE APORTA, Y POR QUE SOLO ESTO
 * Son los datos que dependen de la PERSONA y no de la atencion, asi que se
 * pueden usar aunque las fechas del extracto no se solapen con las de las
 * muestras (el extracto actual es de octubre de 2026 y las muestras van de
 * junio de 2025 a abril de 2026):
 *
 *   historia clinica      <- grupo1.historia   (solo si el documento tiene una)
 *   tipo de documento     <- grupo1.tid
 *   sexo, nacimiento      <- grupo1.sexo, grupo1.fecnacto
 *   asegurador            <- grupo1.eapb       (de la atencion mas reciente)
 *   departamento,
 *   municipio             <- grupo1.municipio  (codigo DANE -> nombres DIVIPOLA)
 *
 * Lo que depende de la atencion (servicio, fecha de ingreso, diagnostico de
 * ingreso) lo sigue haciendo ProyeccionServinte::proyectarEpidemiologia(),
 * porque necesita saber en que episodio se tomo la muestra.
 *
 * QUE NO SE PISA
 *   - En las muestras y los casos solo se llenan campos VACIOS: son campos del
 *     formulario y el equipo los puede haber digitado.
 *   - En el maestro, la historia, el tipo de documento, el sexo y el
 *     nacimiento tambien solo se llenan si estan vacios: pueden venir de
 *     Epicenter. Una historia distinta a la de SERVINTE se cuenta como
 *     conflicto y no se toca (para eso existe servintec:aplicar-hc --forzar).
 *   - Asegurador y procedencia del maestro SI se actualizan, porque solo los
 *     escribe SERVINTE: un extracto mas nuevo trae la EPS vigente. Uno mas
 *     viejo que el que ya los dio no los cambia (columna servinte_corte).
 *
 * PACIENTES NUEVOS
 * Un documento del extracto que no esta en el maestro se crea como paciente,
 * marcado con origen = 'servinte'. Entra sin nombre, porque SERVINTE no lo
 * trae (la columna "Nombre" de Grupo1 es el MUNICIPIO). Cuando su primera
 * muestra llegue desde Epicenter, el importador lo encuentra por documento, le
 * pone el nombre y la muestra hereda los datos complementarios.
 */
class ComplementosServinte
{
    /** Valores de sexo que cuentan como "sin dato" y se pueden completar. */
    private const SEXO_SIN_DATO = ['', 'SIN ESPECIFICAR'];

    /**
     * Campos que una muestra o un caso hereda del maestro:
     * columna en la muestra/caso => columna en pacientes.
     * Departamento y municipio van aparte, como pareja (ver procedencia()).
     */
    private const HEREDABLES = [
        'id_historia'      => 'id_historia',
        'tipo_id'          => 'tipo_identificacion',
        'asegurador'       => 'asegurador',
        'sexo'             => 'sexo',
        'fecha_nacimiento' => 'fecha_nacimiento',
    ];

    /** Tablas que reciben los datos del maestro. */
    private const TABLAS_HEREDERAS = ['seguimiento_microbiologico', 'casos_microorganismo'];

    private const LOTE = 500;

    /**
     * @return array{ok:bool, simulado:bool, corte:?string, documentos:int,
     *               existentes:int, complementados:int, nuevos:int,
     *               historias:int, conflictos_historia:int, historias_ambiguas:int,
     *               campos_pacientes:array<string,int>, seguimientos:int,
     *               campos_seguimientos:array<string,int>, casos:int,
     *               avisos:array<string>}
     */
    public static function aplicar(bool $simular = false, ?callable $progreso = null): array
    {
        $r = [
            'ok'                  => false,
            'simulado'            => $simular,
            'corte'               => null,
            'documentos'          => 0,
            'existentes'          => 0,
            'complementados'      => 0,
            'nuevos'              => 0,
            'historias'           => 0,
            'conflictos_historia' => 0,
            'historias_ambiguas'  => 0,
            'campos_pacientes'    => [],
            'seguimientos'        => 0,
            'campos_seguimientos' => [],
            'casos'               => 0,
            'avisos'              => [],
        ];

        $avanzar = fn (string $m) => $progreso !== null ? $progreso($m) : null;

        $corte = DB::table('servintec_cargas')
            ->where('estado', 'completada')
            ->latest('id')
            ->value('corte_hasta');

        if ($corte === null) {
            $r['avisos'][] = 'No hay un extracto de Servinte cargado: no hay de donde sacar los datos complementarios.';

            return $r;
        }

        $corte = substr((string) $corte, 0, 10);
        $r['corte'] = $corte;

        $avanzar('Leyendo la identidad de cada documento en Servinte...');
        $servinte = self::porDocumento();
        $r['documentos'] = count($servinte);

        $avanzar('Cruzando contra el maestro de pacientes...');
        [$pacientes, $indice, $duplicados] = self::maestro();

        if ($duplicados > 0) {
            $r['avisos'][] = $duplicados.' paciente(s) del maestro comparten documento con otro una vez '
                .'normalizado (puntos, ceros a la izquierda). Se complementa el primero.';
        }

        $actualizar = [];    // id de paciente => cambios
        $nuevos = [];        // filas a insertar
        $crudo = [];         // id de paciente => municipio tal como lo escribe Servinte
        $sinDivipola = [];   // codigos DANE que no estan en el catalogo

        foreach ($servinte as $doc => $s) {
            $p = self::propuesta($doc, $s, $sinDivipola);

            if (! isset($indice[$doc])) {
                $nuevos[] = self::filaNueva($p, $corte);

                if ($p['historia_ambigua']) {
                    $r['historias_ambiguas']++;
                }

                continue;
            }

            $id = $indice[$doc];
            $r['existentes']++;
            $crudo[$id] = $s['municipio_nombre'] ?? null;

            $cambios = self::cambiosMaestro($pacientes[$id], $p, $corte, $r);

            if ($cambios === []) {
                continue;
            }

            $actualizar[$id] = $cambios;
            $pacientes[$id] = array_merge($pacientes[$id], $cambios);

            foreach (array_keys($cambios) as $campo) {
                if ($campo !== 'servinte_corte') {
                    $r['campos_pacientes'][$campo] = ($r['campos_pacientes'][$campo] ?? 0) + 1;
                }
            }
        }

        $r['complementados'] = count(array_filter(
            $actualizar,
            fn ($c) => array_diff(array_keys($c), ['servinte_corte']) !== []
        ));
        $r['nuevos'] = count($nuevos);

        if ($sinDivipola !== []) {
            $r['avisos'][] = 'Estos codigos de municipio no estan en DIVIPOLA, asi que se guardo el '
                .'nombre que trae Servinte y el departamento quedo vacio: '
                .implode(', ', array_keys($sinDivipola)).'.';
        }

        $escribir = function () use ($actualizar, $nuevos, $pacientes, $crudo, $simular, $avanzar, &$r) {
            if (! $simular) {
                $avanzar('Actualizando '.count($actualizar).' paciente(s) existentes...');

                foreach ($actualizar as $id => $cambios) {
                    DB::table('pacientes')->where('id', $id)
                        ->update($cambios + ['updated_at' => now()]);
                }

                $avanzar('Creando '.count($nuevos).' paciente(s) nuevos...');

                foreach (array_chunk($nuevos, self::LOTE) as $lote) {
                    DB::table('pacientes')->insert($lote);
                }
            }

            // Las muestras y los casos heredan del maestro. Se usa el estado
            // del maestro ya con los cambios de arriba (en memoria), asi la
            // simulacion cuenta lo mismo que se escribiria.
            $avanzar('Llenando los campos vacios de muestras y casos...');

            foreach (self::TABLAS_HEREDERAS as $tabla) {
                [$filas, $campos] = self::heredarEnTabla($tabla, $pacientes, $crudo, $simular);

                if ($tabla === 'seguimiento_microbiologico') {
                    $r['seguimientos'] = $filas;
                    $r['campos_seguimientos'] = $campos;
                } else {
                    $r['casos'] = $filas;
                }
            }
        };

        // Todo o nada: si algo falla a la mitad no quedan pacientes creados
        // sin sus muestras actualizadas ni al reves. Son unas pocas decenas de
        // miles de escrituras, que caben de sobra en una transaccion.
        $simular ? $escribir() : DB::transaction($escribir);

        ksort($r['campos_pacientes']);
        ksort($r['campos_seguimientos']);

        if ($r['nuevos'] > 0) {
            $r['avisos'][] = $r['nuevos'].' paciente(s) del extracto no estaban en la base y se '
                .($simular ? 'crearian' : 'crearon').' sin nombre, porque Servinte no lo trae. '
                .'Tomaran el nombre cuando llegue su primera muestra de Epicenter.';
        }

        if ($r['conflictos_historia'] > 0) {
            $r['avisos'][] = $r['conflictos_historia'].' paciente(s) ya tenian una historia clinica distinta '
                .'a la de Servinte y no se cambio. Para revisarlos: php artisan servintec:aplicar-hc';
        }

        if ($r['historias_ambiguas'] > 0) {
            $r['avisos'][] = $r['historias_ambiguas'].' documento(s) tienen mas de una historia clinica en '
                .'Servinte; no se eligio ninguna.';
        }

        $r['avisos'][] = 'El pais de origen, el peso y el egreso no vienen en el extracto de Servinte: '
            .'siguen siendo campos del equipo.';

        $r['ok'] = true;

        return $r;
    }

    /**
     * Completa con el maestro del paciente los campos vacios de una muestra o
     * caso que se va a guardar. Lo usa el importador de Epicenter para que una
     * muestra nueva nazca con los datos complementarios que ya se conocen.
     *
     * @param  array<string,mixed>  $payload   lo que se va a escribir
     * @param  object               $registro  el registro actual (puede ser nuevo)
     * @param  object               $paciente  el paciente dueño
     * @return array<string,mixed>  el payload completado
     */
    public static function heredarDelPaciente(array $payload, object $registro, object $paciente): array
    {
        $vacio = fn (string $col) => self::vacio($col, $payload[$col] ?? null)
                                   && self::vacio($col, $registro->{$col} ?? null);

        foreach (self::HEREDABLES as $col => $pcol) {
            // La EPS depende de la hospitalización en que se tomó la muestra: la
            // pone CruceFechas, que se llama después de guardar.
            if ($col === 'asegurador') {
                continue;
            }

            $valor = self::texto($paciente->{$pcol} ?? null);

            if ($valor !== null && $vacio($col) && ! self::vacio($col, $valor)) {
                $payload[$col] = $valor;
            }
        }

        // Procedencia: solo si la muestra no tiene ninguna de las dos.
        if ($vacio('departamento') && $vacio('municipio') && filled($paciente->departamento ?? null)) {
            $payload['departamento'] = $paciente->departamento;
            $payload['municipio'] = $paciente->municipio;
        }

        return $payload;
    }

    // ── lectura ─────────────────────────────────────────────────────────

    /**
     * Lo que dice SERVINTE de cada documento. Para cada campo se toma el valor
     * de la atencion mas reciente que lo traiga (el numero de episodio es
     * consecutivo), asi la EPS es la vigente y un campo vacio en la ultima
     * atencion no borra el que traia una anterior.
     *
     * @return array<string, array<string,mixed>>  documento normalizado => datos
     */
    private static function porDocumento(): array
    {
        $campos = ['numero_documento', 'tipo_documento', 'sexo', 'fecha_nacimiento',
                   'municipio_cod', 'municipio_nombre', 'eapb'];
        $docs = [];

        DB::table('servintec_grupo1')
            ->select(array_merge(['id', 'episodio', 'documento_norm', 'historia'], $campos))
            ->whereNotNull('documento_norm')
            ->orderBy('id')
            ->chunk(5000, function ($filas) use (&$docs, $campos) {
                foreach ($filas as $f) {
                    $doc = Identidad::documentoCruzable($f->documento_norm);

                    if ($doc === null) {
                        continue;
                    }

                    $ep = (int) preg_replace('/\D/', '', (string) $f->episodio);
                    $d = $docs[$doc] ?? ['historias' => [], 'ep' => []];

                    if (filled($f->historia)) {
                        $d['historias'][trim((string) $f->historia)] = true;
                    }

                    foreach ($campos as $c) {
                        if (filled($f->{$c}) && $ep >= ($d['ep'][$c] ?? -1)) {
                            $d[$c] = $f->{$c};
                            $d['ep'][$c] = $ep;
                        }
                    }

                    $docs[$doc] = $d;
                }
            });

        return $docs;
    }

    /**
     * El maestro de pacientes en memoria, con su indice por documento
     * normalizado (el mismo criterio con el que se cruzan las fuentes).
     *
     * @return array{0: array<int,array<string,mixed>>, 1: array<string,int>, 2: int}
     */
    private static function maestro(): array
    {
        $pacientes = [];
        $indice = [];
        $duplicados = 0;

        DB::table('pacientes')
            ->select('id', 'identificador_unico', 'id_historia', 'tipo_identificacion', 'sexo',
                     'fecha_nacimiento', 'asegurador', 'departamento', 'municipio', 'servinte_corte', 'proa_corte')
            ->orderBy('id')
            ->chunk(5000, function ($filas) use (&$pacientes, &$indice, &$duplicados) {
                foreach ($filas as $f) {
                    $fila = (array) $f;
                    $fila['fecha_nacimiento'] = self::soloFecha($fila['fecha_nacimiento']);
                    $fila['servinte_corte'] = self::soloFecha($fila['servinte_corte']);
                    $fila['proa_corte'] = self::soloFecha($fila['proa_corte']);
                    $pacientes[$f->id] = $fila;

                    $doc = Identidad::documentoCruzable($f->identificador_unico);

                    if ($doc === null) {
                        continue;
                    }

                    if (isset($indice[$doc])) {
                        $duplicados++;
                        continue;
                    }

                    $indice[$doc] = $f->id;
                }
            });

        return [$pacientes, $indice, $duplicados];
    }

    // ── decisiones ──────────────────────────────────────────────────────

    /**
     * Valores que SERVINTE propone para un documento, ya en el formato de la
     * pagina.
     *
     * @param  array<string,bool>  $sinDivipola  acumula codigos no reconocidos
     */
    private static function propuesta(string $doc, array $s, array &$sinDivipola): array
    {
        $historias = array_keys($s['historias']);
        $lugar = Divipola::municipio($s['municipio_cod'] ?? null);

        if ($lugar === null && filled($s['municipio_cod'] ?? null)) {
            $sinDivipola[(string) $s['municipio_cod']] = true;
        }

        return [
            'identificador_unico' => self::texto($s['numero_documento'] ?? null) ?? $doc,
            'tipo_identificacion' => self::recortar($s['tipo_documento'] ?? null, 20),
            'id_historia'         => count($historias) === 1 ? self::recortar($historias[0], 50) : null,
            'historia_ambigua'    => count($historias) > 1,
            'sexo'                => self::sexo($s['sexo'] ?? null),
            'fecha_nacimiento'    => self::soloFecha($s['fecha_nacimiento'] ?? null),
            'asegurador'          => self::recortar($s['eapb'] ?? null, 255),
            // Sin codigo reconocido se guarda al menos el nombre de Servinte.
            'departamento'        => $lugar['departamento'] ?? null,
            'municipio'           => $lugar['municipio'] ?? self::recortar($s['municipio_nombre'] ?? null, 150),
        ];
    }

    /** Cambios a escribir en un paciente que ya existe. */
    private static function cambiosMaestro(array $p, array $s, string $corte, array &$r): array
    {
        $cambios = [];

        // Historia clinica: se llena si esta vacia; si ya hay otra, no se toca.
        if (blank($p['id_historia'])) {
            if ($s['id_historia'] !== null) {
                $cambios['id_historia'] = $s['id_historia'];
                $r['historias']++;
            } elseif ($s['historia_ambigua']) {
                $r['historias_ambiguas']++;
            }
        } elseif ($s['id_historia'] !== null
            && Identidad::historia($p['id_historia']) !== Identidad::historia($s['id_historia'])) {
            $r['conflictos_historia']++;
        }

        foreach (['tipo_identificacion', 'sexo', 'fecha_nacimiento'] as $c) {
            if ($s[$c] !== null && self::vacio($c, $p[$c]) && ! self::vacio($c, $s[$c])) {
                $cambios[$c] = $s[$c];
            }
        }

        // Asegurador y procedencia: los escribe solo SERVINTE, asi que manda
        // el extracto mas reciente.
        if ($p['servinte_corte'] === null || $p['servinte_corte'] <= $corte) {
            foreach (['asegurador', 'departamento', 'municipio'] as $c) {
                // Una orden de PROA mas nueva que el extracto ya dio la EPS vigente.
                if ($c === 'asegurador' && $p['proa_corte'] !== null && $p['proa_corte'] > $corte) {
                    continue;
                }

                if ($s[$c] !== null && $s[$c] !== $p[$c]) {
                    $cambios[$c] = $s[$c];
                }
            }

            if ($p['servinte_corte'] !== $corte) {
                $cambios['servinte_corte'] = $corte;
            }
        }

        return $cambios;
    }

    /** Fila para un paciente que SERVINTE trae y la base no tiene. */
    private static function filaNueva(array $s, string $corte): array
    {
        return [
            'nombre'              => null,   // SERVINTE no trae el nombre
            'identificador_unico' => $s['identificador_unico'],
            'tipo_identificacion' => $s['tipo_identificacion'],
            'id_historia'         => $s['id_historia'],
            'sexo'                => $s['sexo'],
            'fecha_nacimiento'    => $s['fecha_nacimiento'],
            'asegurador'          => $s['asegurador'],
            'departamento'        => $s['departamento'],
            'municipio'           => $s['municipio'],
            'origen'              => 'servinte',
            'servinte_corte'      => $corte,
            'created_at'          => now(),
            'updated_at'          => now(),
        ];
    }

    /**
     * Llena los campos vacios de una tabla (muestras o casos) con lo que sabe
     * el maestro de cada paciente.
     *
     * @param  array<int,array<string,mixed>>  $pacientes
     * @param  array<int,?string>              $crudo  municipio tal como lo escribe Servinte
     * @return array{0:int, 1:array<string,int>}  filas tocadas, conteo por campo
     */
    private static function heredarEnTabla(string $tabla, array $pacientes, array $crudo, bool $simular): array
    {
        if (! Schema::hasTable($tabla)) {
            return [0, []];
        }

        $heredables = array_filter(
            self::HEREDABLES,
            fn ($col) => Schema::hasColumn($tabla, $col),
            ARRAY_FILTER_USE_KEY
        );
        $conProcedencia = Schema::hasColumn($tabla, 'departamento') && Schema::hasColumn($tabla, 'municipio');

        $conNota = Schema::hasColumn($tabla, 'cruce_datos');

        $columnas = array_merge(['id', 'paciente_id'], array_keys($heredables),
                                $conProcedencia ? ['departamento', 'municipio'] : [], $conNota ? ['cruce_datos'] : []);

        $filas = 0;
        $porCampo = [];
        $updates = [];

        DB::table($tabla)
            ->select($columnas)
            ->whereNotNull('paciente_id')
            ->orderBy('id')
            ->chunk(2000, function ($registros) use ($pacientes, $crudo, $heredables, $conProcedencia, $conNota,
                                                     &$filas, &$porCampo, &$updates) {
                foreach ($registros as $reg) {
                    $p = $pacientes[$reg->paciente_id] ?? null;

                    if ($p === null) {
                        continue;
                    }

                    $cambios = [];

                    foreach ($heredables as $col => $pcol) {
                        if ($col === 'asegurador' && MaestroPacientes::aseguradorEsDeProa((object) $p)) {
                            continue;
                        }

                        $valor = $p[$pcol] ?? null;

                        if (! self::vacio($col, $valor) && self::vacio($col, $reg->{$col})) {
                            $cambios[$col] = $valor;
                        }
                    }

                    if ($conProcedencia) {
                        $cambios += self::procedencia($reg, $p, $crudo[$reg->paciente_id] ?? null);
                    }

                    if ($cambios === []) {
                        continue;
                    }

                    $filas++;

                    foreach (array_keys($cambios) as $c) {
                        $porCampo[$c] = ($porCampo[$c] ?? 0) + 1;
                    }

                    // Se anota para que el cruce ponga después la EPS de la
                    // hospitalización, si llega (ver CruceFechas).
                    if ($conNota && isset($cambios['asegurador'])) {
                        $nota = ['asegurador' => $cambios['asegurador']] + (json_decode((string) $reg->cruce_datos, true) ?: []);
                        ksort($nota);
                        $cambios['cruce_datos'] = json_encode($nota);
                    }

                    $updates[$reg->id] = $cambios;
                }
            });

        // Se escribe despues de leer, para no modificar la tabla mientras se
        // recorre por bloques.
        if (! $simular) {
            foreach ($updates as $id => $cambios) {
                DB::table($tabla)->where('id', $id)->update($cambios + ['updated_at' => now()]);
            }
        }

        return [$filas, $porCampo];
    }

    /**
     * Departamento y municipio de una muestra, como pareja: el selector del
     * formulario necesita los dos para mostrar el municipio.
     *
     * Se escriben si la muestra no tiene departamento y su municipio esta
     * vacio o es el mismo de SERVINTE escrito a su manera. Esto ultimo arregla
     * los "CALI" sin departamento que dejo la proyeccion anterior, que el
     * selector no reconoce (en DIVIPOLA es "SANTIAGO DE CALI"). Un municipio
     * distinto que escribio el equipo no se toca.
     */
    private static function procedencia(object $reg, array $p, ?string $crudo): array
    {
        if (blank($p['departamento'] ?? null) || filled($reg->departamento)) {
            return [];
        }

        $actual = self::comparable($reg->municipio);

        if ($actual === ''
            || $actual === self::comparable($p['municipio'])
            || ($crudo !== null && $actual === self::comparable($crudo))) {
            return ['departamento' => $p['departamento'], 'municipio' => $p['municipio']];
        }

        return [];
    }

    // ── formatos ────────────────────────────────────────────────────────

    private static function vacio(string $columna, mixed $valor): bool
    {
        $texto = mb_strtoupper(trim((string) ($valor ?? '')));

        return $columna === 'sexo'
            ? in_array($texto, self::SEXO_SIN_DATO, true)
            : $texto === '';
    }

    /** M y F como los guarda Epicenter; la I de Servinte (indeterminado) como "SIN ESPECIFICAR". */
    private static function sexo(mixed $valor): ?string
    {
        return match (mb_strtoupper(trim((string) ($valor ?? '')))) {
            'M'     => 'M',
            'F'     => 'F',
            'I'     => 'SIN ESPECIFICAR',
            default => null,
        };
    }

    private static function comparable(mixed $valor): string
    {
        $texto = Str::ascii(mb_strtoupper(trim((string) ($valor ?? ''))));

        return preg_replace('/\s+/', ' ', $texto) ?? $texto;
    }

    private static function soloFecha(mixed $valor): ?string
    {
        if ($valor instanceof \DateTimeInterface) {
            return $valor->format('Y-m-d');
        }

        $texto = trim((string) ($valor ?? ''));

        return $texto === '' ? null : substr($texto, 0, 10);
    }

    private static function texto(mixed $valor): ?string
    {
        if ($valor instanceof \DateTimeInterface) {
            return $valor->format('Y-m-d');
        }

        $texto = trim((string) ($valor ?? ''));

        return $texto === '' ? null : $texto;
    }

    private static function recortar(mixed $valor, int $largo): ?string
    {
        $texto = self::texto($valor);

        return $texto === null ? null : mb_substr($texto, 0, $largo);
    }
}
