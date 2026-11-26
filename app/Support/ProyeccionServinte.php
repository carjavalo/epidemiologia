<?php

namespace App\Support;

use App\Models\EncabezadoProcedimiento;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Proyecta las ordenes de medicamento de SERVINTE sobre deta_procedimientos,
 * que es la tabla que alimenta el bloque PROA del formulario.
 *
 * POR QUE ESTA TABLA Y NO OTRA
 * El bloque PROA de la pagina lee filas de deta_procedimientos (su formulario
 * manda `id_deta_procedimiento`), una fila por administracion de antibiotico.
 * Ese es exactamente el grano de la hoja MedicaInsumos de SERVINTE. Antes esas
 * filas las llenaba el TXT de PROA; ahora las llena SERVINTE, en los MISMOS
 * campos. No se crea ningun bloque ni formulario nuevo.
 *
 * UNA MEJORA QUE TRAE EL CAMBIO
 * El TXT de PROA empacaba dosis, via, frecuencia y duracion en un solo campo
 * de texto ("1400 MILIGRAMOS, ENDOVENOSA, Cada 8 horas, por 24 HORAS") que
 * habia que desarmar. SERVINTE los entrega en columnas separadas, asi que no
 * hay que interpretar texto libre.
 *
 * COMO SE SEPARAN LOS ANTIMICROBIANOS DE LOS INSUMOS
 * SERVINTE no marca cual item es antimicrobiano: de sus 1.520 items, la mayoria
 * son gasas, jeringas y soluciones. El diccionario que se usa para filtrar es
 * el historial del propio hospital: los 151 nombres distintos que PROA ya
 * registro en Antimicrobiano, reducidos a sus 108 principios activos. Medido
 * sobre el extracto real: pasan 83 items y 3.173 ordenes; quedan fuera gasas,
 * jeringas, acetaminofen, dipirona y omeprazol.
 *
 * Si el historial de PROA estuviera vacio no habria diccionario, y en ese caso
 * se avisa en vez de meter 66.990 insumos al bloque PROA.
 */
class ProyeccionServinte
{
    /**
     * Antimicrobianos que usa el hospital: principio activo => nombre con el
     * que el equipo lo registra.
     *
     * POR QUE ESTA EMPOTRADO Y NO SE CONSULTA DE LA BASE
     * Antes el diccionario se leia de deta_procedimientos.Antimicrobiano, que
     * es la misma tabla que este proyector llena. Al vaciar la base antes de un
     * cargue nuevo (que es lo previsto) el diccionario quedaba vacio y no se
     * reconocia ni un antibiotico: el bloque PROA quedaba mudo para siempre.
     * Se extrajo del historial real del hospital (11.972 filas, 151 nombres
     * distintos) y se dejo fijo aqui.
     *
     * POR QUE IMPORTA EL NOMBRE Y NO SOLO EL PRINCIPIO
     * RegistrosController agrupa los cursos de tratamiento por este valor en
     * mayusculas antes de pasarlo a ProaCursos. Si una fila dijera
     * "Cefazolina x 1 gr Vial" y otra "Cefazolina x 500 mg", serian dos
     * antibioticos distintos y cada uno abriria su propio curso de 7 dias. Con
     * el nombre canonico ambas presentaciones caen en CEFAZOLINA, que es como
     * lo tiene el historial.
     *
     * Se conservan tal cual los errores de digitacion del historial
     * (AMPCIILINA SULBACTAN, CEFAXOLINA, MEROPNEM): son parte del vocabulario
     * que ya existe en la base y quitarlos separaria las filas viejas de las
     * nuevas.
     */
    private const ANTIMICROBIANOS = [
        'aciclovir'       => 'ACICLOVIR',
        'albendazol'      => 'ALBENDAZOL',
        'amikacina'       => 'AMIKACINA',
        'amoxacilina'     => 'AMOXACILINA',
        'amoxicilina'     => 'AMOXICILINA',
        'amoxifloxacina'  => 'AMOXIFLOXACINA',
        'ampciilina'      => 'AMPCIILINA SULBACTAN',
        'ampicilina'      => 'AMPICILINA',
        'anfotericina'    => 'ANFOTERICINA B LIPOSOMAL',
        'artemether'      => 'ARTEMETHER/LUMEFANTRINA',
        'atazanavir'      => 'ATAZANAVIR/RITONAVIR',
        'azitromicina'    => 'AZITROMICINA',
        'aztreonam'       => 'AZTREONAM',
        'aztrztreonam'    => 'AZTRZTREONAM',
        'bedaquilina'     => 'BEDAQUILINA',
        'bedaquiline'     => 'BEDAQUILINE',
        'bictegravir'     => 'BICTEGRAVIR + EMTRICITABINA + TENOFOVIR (50 + 200 + 25) MG',
        'caspofungina'    => 'CASPOFUNGINA',
        'cefalexina'      => 'CEFALEXINA',
        'cefalotina'      => 'CEFALOTINA',
        'cefaxolina'      => 'CEFAXOLINA',
        'cefazolina'      => 'CEFAZOLINA',
        'cefepime'        => 'CEFEPIME',
        'cefotaxime'      => 'CEFOTAXIME',
        'ceftarolina'     => 'CEFTAROLINA',
        'ceftaroline'     => 'CEFTAROLINE',
        'ceftazidima'     => 'CEFTAZIDIMA/AVIBACTAM',
        'ceftazidime'     => 'CEFTAZIDIME/AVIBACTAM 2 GR/0.5 GR/10 ML',
        'ceftolozano'     => 'CEFTOLOZANO 1 GR + TAZOBACTAM 0.5 GR',
        'ceftriaxona'     => 'CEFTRIAXONA',
        'ceftrixona'      => 'CEFTRIXONA',
        'ciprofloxacina'  => 'CIPROFLOXACINA',
        'ciprofloxacino'  => 'CIPROFLOXACINO',
        'ciprofolxacina'  => 'CIPROFOLXACINA',
        'ciprpfloxacino'  => 'CIPRPFLOXACINO',
        'claritormicina'  => 'CLARITORMICINA',
        'claritromicina'  => 'CLARITROMICINA',
        'clidamicina'     => 'CLIDAMICINA',
        'clindamicina'    => 'CLINDAMICINA',
        'clofazimina'     => 'CLOFAZIMINA',
        'clotrimazol'     => 'CLOTRIMAZOL',
        'dapsona'         => 'DAPSONA',
        'daptomicina'     => 'DAPTOMICINA',
        'darunavi'        => 'DARUNAVI ETANOLATO',
        'darunavir'       => 'DARUNAVIR/RITONAVIR',
        'dolutegravir'    => 'DOLUTEGRAVIR',
        'doxicicilina'    => 'DOXICICILINA',
        'doxiciclina'     => 'DOXICICLINA',
        'doxicilina'      => 'DOXICILINA',
        'efavirenz'       => 'EFAVIRENZ',
        'emtricetabina'   => 'EMTRICETABINA/TENOFOVIR',
        'emtricitabina'   => 'EMTRICITABINA',
        'eritromicina'    => 'ERITROMICINA',
        'ertapenem'       => 'ERTAPENEM',
        'ertapenen'       => 'ERTAPENEN',
        'ertapenm'        => 'ERTAPENM',
        'etambutol'       => 'ETAMBUTOL',
        'flucitosina'     => 'FLUCITOSINA',
        'fluconazol'      => 'FLUCONAZOL',
        'fluconzaol'      => 'FLUCONZAOL',
        'fosfomicina'     => 'FOSFOMICINA',
        'ganciclovir'     => 'GANCICLOVIR',
        'gancliclovir'    => 'GANCLICLOVIR',
        'gentamcina'      => 'GENTAMCINA',
        'gentamicina'     => 'GENTAMICINA',
        'isoniazida'      => 'ISONIAZIDA',
        'itraconazol'     => 'ITRACONAZOL',
        'ivermetica'      => 'IVERMETICA',
        'lamivudina'      => 'LAMIVUDINA/DOLUTEGRAVIR',
        'levofloxacina'   => 'LEVOFLOXACINA',
        'levofloxacino'   => 'LEVOFLOXACINO',
        'linezolid'       => 'LINEZOLID',
        'meropenem'       => 'MEROPENEM',
        'meropnem'        => 'MEROPNEM',
        'metronidazol'    => 'METRONIDAZOL',
        'metronizadol'    => 'METRONIZADOL',
        'moxifloxacina'   => 'MOXIFLOXACINA',
        'moxifloxacino'   => 'MOXIFLOXACINO',
        'nitrofurantoina' => 'NITROFURANTOINA',
        'oseltamivir'     => 'OSELTAMIVIR',
        'oxacilina'       => 'OXACILINA',
        'pencilina'       => 'PENCILINA CRISTALINA',
        'peniciilina'     => 'PENICIILINA CRISTALINA',
        'penicilina'      => 'PENICILINA BENZATINICA',
        'piperaciclina'   => 'PIPERACICLINA/TAZOBACTAM',
        'piperacilina'    => 'PIPERACILINA/TAZOBACTAM',
        'pirazinamida'    => 'PIRAZINAMIDA',
        'polimixina'      => 'POLIMIXINA B',
        'posaconazol'     => 'POSACONAZOL MICROCINADO',
        'pretomanid'      => 'PRETOMANID',
        'pretomanida'     => 'PRETOMANIDA',
        'primaquina'      => 'PRIMAQUINA',
        'protomanid'      => 'PROTOMANID 200 MG',
        'raltegravir'     => 'RALTEGRAVIR',
        'rifampicina'     => 'RIFAMPICINA/ISONIAZIDA',
        'tenofovir'       => 'TENOFOVIR/EMTRICITABINA',
        'tetraconjugado'  => 'TETRACONJUGADO',
        'tigeciclina'     => 'TIGECICLINA',
        'trimetoprim'     => 'TRIMETOPRIM/SULFAMETOXAZOL',
        'trimetoprin'     => 'TRIMETOPRIN + SULFAMETOXAZOL',
        'trimetroprim'    => 'TRIMETROPRIM 80/400',
        'valacilovir'     => 'VALACILOVIR',
        'valganciclovir'  => 'VALGANCICLOVIR',
        'vancomicina'     => 'VANCOMICINA',
        'vanganciclovir'  => 'VANGANCICLOVIR',
        'voriconazol'     => 'VORICONAZOL',
        'zidovudina'      => 'ZIDOVUDINA',
    ];

    /**
     * @return array{procesados:int, actualizados:int, sinPaciente:int,
     *                omitidos:int, avisos:array<string>, items:int}
     */
    public static function proyectarProa(?int $cargaId = null): array
    {
        $avisos = [];
        $raices = self::principiosConocidos();

        if ($raices === []) {
            return [
                'procesados'   => 0,
                'actualizados' => 0,
                'sinPaciente'  => 0,
                'omitidos'     => 0,
                'items'        => 0,
                'avisos'       => [
                    'No hay historial de antimicrobianos en PROA, asi que no se puede '
                    .'distinguir que items de Servinte son antibioticos y cuales son insumos. '
                    .'No se proyecto ninguna orden.',
                ],
            ];
        }

        // Entran TODAS las ordenes, pero marcadas: cuales son antimicrobianos
        // (que llevan curso de tratamiento) y cuales son otros medicamentos o
        // insumos. Antes solo entraban los antimicrobianos y el resto se
        // quedaba fuera del bloque PROA.
        $items = DB::table('servintec_medicamentos')
            ->whereNotNull('nombre_item')
            ->when($cargaId !== null, fn ($q) => $q->where('carga_id', $cargaId))
            ->distinct()
            ->pluck('nombre_item');

        if ($items->isEmpty()) {
            return [
                'procesados' => 0, 'actualizados' => 0, 'sinPaciente' => 0, 'omitidos' => 0,
                'items' => 0,
                'avisos' => ['El extracto no trae ninguna orden de medicamento.'],
            ];
        }

        // nombre del item => es antimicrobiano, resuelto una sola vez
        $esAntibiotico = [];
        foreach ($items as $n) {
            $esAntibiotico[$n] = in_array(self::principio($n), $raices, true);
        }

        $itemsAntibiotico = collect(array_keys(array_filter($esAntibiotico)));

        // NO se borra nada de deta_procedimientos, a proposito.
        //
        // Las dosis se agrupan en cursos de tratamiento (App\Support\ProaCursos:
        // un curso dura 7 dias y una dosis a 7 o mas dias abre un curso nuevo),
        // y ese calculo se hace al LEER, sobre las filas que haya. Si al cargar
        // el extracto de un mes se borrara la proyeccion anterior, se irian los
        // meses ya cargados y con ellos sus cursos. El extracto se va a cargar
        // mes por mes, asi que cada cargue solo agrega lo suyo.
        //
        // Lo que si hay que evitar es proyectar DOS VECES el mismo archivo. Se
        // reconoce por la huella del archivo, que ya guarda servintec_cargas:
        // mismo archivo = misma huella = ya esta proyectado.
        $huella = $cargaId === null
            ? null
            : DB::table('servintec_cargas')->where('id', $cargaId)->value('huella');

        $marca = $huella === null ? null : 'huella '.substr($huella, 0, 12);

        if ($marca !== null && EncabezadoProcedimiento::where('Nom_procedimiento', 'like', '%'.$marca.'%')->exists()) {
            return [
                'procesados' => 0, 'actualizados' => 0, 'sinPaciente' => 0, 'omitidos' => 0,
                'items' => 0,
                'avisos' => ['Este extracto ya se habia cargado antes (misma huella de archivo), '
                    .'asi que sus antimicrobianos no se volvieron a proyectar. No se duplico nada.'],
            ];
        }

        $encabezado = EncabezadoProcedimiento::create([
            'fecha_procedimiento' => now(),
            'Nom_procedimiento'   => 'Importacion Servinte '.now()->format('Y-m-d H:i:s')
                                     .($marca === null ? '' : ' ['.$marca.']'),
        ]);

        $identidad = self::identidadPorEpisodio();
        $diagnostico = self::diagnosticoPorEpisodio();
        $diasPorItem = self::diasDeAntibiotico();

        // Llaves de las dosis que ya estan en la tabla, para no repetirlas.
        // La huella del archivo (arriba) cubre el caso de volver a subir el
        // mismo extracto; esto cubre el caso de un extracto que SE SOLAPE con
        // otro ya cargado (por ejemplo uno trimestral despues de uno mensual).
        // Se compara por lo que identifica una administracion: atencion,
        // antibiotico, fecha y dosis.
        // Se cuenta CUANTAS filas hay ya con cada llave, no solo si hay alguna.
        // Un paciente puede recibir el mismo farmaco varias veces el mismo dia
        // (c/8h son tres ordenes identicas) y Servinte no trae hora, asi que
        // son indistinguibles entre si. Guardando el conteo, un archivo que
        // trae tres se inserta completo, y volver a cargarlo no agrega nada.
        $yaEstan = [];

        foreach (DB::table('deta_procedimientos')
            ->select('Cod_Episodio', 'Antimicrobiano', 'Fec_Sumistro', 'Cantidad')
            ->whereNotNull('Cod_Episodio')
            ->cursor() as $f) {
            $k = self::llaveDosis($f->Cod_Episodio, $f->Antimicrobiano, $f->Fec_Sumistro, $f->Cantidad);
            $yaEstan[$k] = ($yaEstan[$k] ?? 0) + 1;
        }

        $vistas = [];   // cuantas de cada llave trae ESTE archivo

        $procesados = 0;
        $sinPaciente = 0;
        $repetidas = 0;
        $antimicrobianos = 0;   // las que llevan curso de tratamiento
        $otros = 0;             // demas medicamentos e insumos
        $lote = [];

        // Se filtra por el cargue: un archivo solo proyecta lo que ese archivo
        // trajo. Sin esto, subir un archivo equivocado (que no reconoce ninguna
        // hoja y no escribe nada) volveria a proyectar las ordenes del cargue
        // anterior como si fueran nuevas.
        $ordenes = DB::table('servintec_medicamentos')
            ->whereNotNull('nombre_item')
            ->when($cargaId !== null, fn ($q) => $q->where('carga_id', $cargaId))
            ->orderBy('episodio')
            ->orderBy('fecha_orden')
            ->cursor();

        foreach ($ordenes as $o) {
            $id = $identidad[$o->episodio] ?? null;

            if ($id === null) {
                // La orden existe pero su episodio no esta en Grupo1 (el
                // extracto trae 5 episodios creados despues del corte).
                $sinPaciente++;
                continue;
            }

            $dx = $diagnostico[$o->episodio] ?? null;
            $clave = $o->episodio.'|'.$o->codigo_item;

            $anti = $esAntibiotico[$o->nombre_item] ?? false;

            // Para un antimicrobiano se guarda el nombre canonico del hospital
            // (CEFAZOLINA), porque es la llave por la que se agrupan los cursos
            // de tratamiento. Para lo demas se guarda el nombre del item tal
            // cual: no hay principio activo que canonizar en una jeringa.
            $antimicrobiano = $anti
                ? self::nombreCanonico($o->nombre_item)
                : self::recortar($o->nombre_item, 100);

            $cantidad = self::recortar(trim($o->dosis.' '.$o->unidad), 50);
            $llave = self::llaveDosis($o->episodio, $antimicrobiano, $o->fecha_orden, $cantidad);

            $vistas[$llave] = ($vistas[$llave] ?? 0) + 1;

            // Solo se salta si la tabla YA tiene esta repeticion. Asi las
            // ordenes legitimamente repetidas del mismo dia entran todas, y
            // recargar el mismo archivo no agrega ninguna.
            if ($vistas[$llave] <= ($yaEstan[$llave] ?? 0)) {
                $repetidas++;
                continue;
            }

            $lote[] = [
                'id_procedi'        => $encabezado->id_procedimiento,
                'Cod_Episodio'      => $o->episodio,
                'Cod_Sala'          => null,                      // Servinte no lo trae
                // El servicio DONDE SE ORDENO el antibiotico, no el ultimo de la
                // atencion: si el paciente paso de urgencias a UCI, la orden de
                // urgencias tiene que quedar con urgencias.
                'Nom_Sala'          => self::servicioEnLaFecha($o->episodio, substr((string) $o->fecha_orden, 0, 10))
                                       ?? $id->servicio,
                'Num_Cama'          => null,                      // no viene en el extracto
                'F_Ingreso'         => self::ingresoReal($o->episodio),
                'Cod_Eps'           => null,                      // solo viene el nombre
                'Nom_Eps'           => $id->eapb,
                'Hist_Clinica'      => $id->historia,
                'Tipo_Ident'        => $id->tipo_documento,
                'Num_Ident'         => $id->numero_documento,
                'Edad'              => self::edad($id->fecha_nacimiento, $o->fecha_orden),
                'Sexo'              => $id->sexo,
                'Servicio'          => self::servicioEnLaFecha($o->episodio, substr((string) $o->fecha_orden, 0, 10))
                                       ?? $id->servicio,
                'Estado'            => null,
                'Medico_Trata'      => null,                      // no viene en el extracto
                'Cod_Diag'          => $dx->cie10 ?? null,
                'CIE10'             => $dx->cie10 ?? null,
                'Diagnostico'       => $dx->nombre ?? null,
                // Se respeta la convencion que ya tiene la tabla:
                // Antimicrobiano = el principio en mayusculas (CEFAZOLINA),
                // Presentacion   = el nombre comercial completo.
                // Es lo que permite que los cursos de tratamiento agrupen bien.
                'Antimicrobiano'    => $antimicrobiano,
                'es_antimicrobiano' => $anti,
                // La dosis va con su unidad: "2" sola no dice si son 2 viales
                // o 2 miligramos, y el revisor de PROA califica la dosis con
                // este valor.
                'Cantidad'          => $cantidad,
                'Presentacion'      => self::recortar($o->nombre_item, 50),
                'Via_Aplicacion'    => self::recortar($o->via, 50),
                'Tiem_Horas'        => self::recortar($o->frecuencia, 50),
                'Dias_Antibioticos' => $diasPorItem[$clave] ?? 1,
                'Fec_Sumistro'      => $o->fecha_orden,
                'Ho_Sumisnistro'    => null,                      // Servinte no trae hora
                'created_at'        => now(),
                'updated_at'        => now(),
            ];

            $procesados++;
            $anti ? $antimicrobianos++ : $otros++;

            if (count($lote) >= 500) {
                DB::table('deta_procedimientos')->insert($lote);
                $lote = [];
            }
        }

        if ($lote !== []) {
            DB::table('deta_procedimientos')->insert($lote);
        }

        if ($sinPaciente > 0) {
            $avisos[] = $sinPaciente.' orden(es) de medicamento cuyo episodio no esta en la '
                .'hoja Grupo1 del extracto: no se pudo saber de que paciente son.';
        }

        if ($repetidas > 0) {
            $avisos[] = $repetidas.' orden(es) ya estaban registradas (misma atencion, '
                .'antibiotico, fecha y dosis), asi que no se volvieron a agregar.';
        }

        $avisos[] = 'De los '.number_format($items->count(), 0, ',', '.').' medicamentos e insumos '
            .'distintos del extracto, '.$itemsAntibiotico->count().' se reconocieron como '
            .'antimicrobianos. Entraron todas las ordenes: las de antimicrobiano llevan curso '
            .'de tratamiento, el resto aparece en la lista de otros medicamentos e insumos.';

        return [
            'procesados'      => $procesados,
            'actualizados'    => 0,
            'sinPaciente'     => $sinPaciente,
            'omitidos'        => 0,
            'items'           => $itemsAntibiotico->count(),
            'antimicrobianos' => $antimicrobianos,
            'otros'           => $otros,
            'avisos'          => $avisos,
        ];
    }

    /**
     * Llena desde SERVINTE los campos del bloque de EPIDEMIOLOGIA que el
     * extracto puede dar.
     *
     * QUE NO PUEDE VENIR DE SERVINTE, Y NO ES UNA DECISION
     * Las seis hojas del extracto tienen 121 columnas entre todas y NINGUNA es
     * de microbiologia: no hay microorganismo, ni cultivo, ni tipo de muestra,
     * ni sensibilidad, ni numero de reporte, ni fecha de toma. Esos diez campos
     * del bloque solo pueden venir de Epicenter, que es el sistema del
     * laboratorio. Se verifico leyendo los encabezados de las seis hojas.
     *
     * QUE SI PUEDE, y es lo que hace este metodo:
     *
     *   nivel PACIENTE (solo necesita el documento, funciona siempre)
     *     asegurador          <- grupo1.eapb
     *     municipio           <- grupo1.municipio_nombre
     *
     *   nivel ATENCION (necesita saber en que episodio fue la muestra)
     *     ubicacion           <- el servicio donde estaba el dia de la toma
     *     fecha_ingreso_hosp  <- la entrada del primer movimiento
     *     diagnostico_ingreso <- cie10 marcado como diagnostico de ingreso
     *
     * NO se escribe 'egreso': ese campo es el estado vital del paciente
     * (VIVO / MUERTO / N/A), no una fecha. Servinte solo trae la fecha de
     * egreso, que es otra cosa.
     *
     * Ninguno de los seis campos pisa un dato que ya exista: todos son campos
     * del formulario y el equipo los digita a mano.
     *
     * Los de nivel atencion dependen de que el extracto cubra la fecha de la
     * muestra. Con el extracto del 1 al 16 de octubre de 2026 eso da cero,
     * porque las muestras van de junio de 2025 a julio de 2026. El mecanismo
     * queda listo y se llena solo cuando llegue el extracto del periodo
     * correcto.
     *
     * @return array{pacientes:int, atenciones:int, campos:array<string,int>, avisos:array<string>}
     */
    public static function proyectarEpidemiologia(): array
    {
        $resolvedor = new ResolucionServinte(precargar: true);
        $avisos = [];

        if (! $resolvedor->hayExtracto()) {
            return ['pacientes' => 0, 'atenciones' => 0, 'campos' => [],
                    'avisos' => ['No hay extracto de Servinte cargado.']];
        }

        // Datos de nivel paciente: uno por documento. Se toma el episodio mas
        // reciente, que es el que tiene la EPS vigente.
        $porDocumento = [];

        DB::table('servintec_grupo1')
            ->select('documento_norm', 'eapb', 'municipio_nombre')
            ->whereNotNull('documento_norm')
            ->orderBy('episodio')
            ->chunk(5000, function ($filas) use (&$porDocumento) {
                foreach ($filas as $f) {
                    $porDocumento[$f->documento_norm] = $f;
                }
            });

        $dxIngreso = self::diagnosticoDeIngresoPorEpisodio();
        $episodios = self::ventanaPorEpisodio();

        $campos = ['asegurador' => 0, 'municipio' => 0, 'ubicacion' => 0,
                   'fecha_ingreso_hosp' => 0, 'diagnostico_ingreso' => 0];
        $pacientes = 0;
        $atenciones = 0;

        // Se traen los valores actuales porque NO se pisa lo que ya tiene dato:
        // estos seis son campos del formulario y el equipo los digita a mano.
        // Es la misma regla que usa el importador de micro sobre pacientes.
        foreach (DB::table('seguimiento_microbiologico')
            ->select('id', 'identificador_unico', 'fecha_toma_muestra',
                     'asegurador', 'municipio', 'ubicacion',
                     'fecha_ingreso_hosp', 'diagnostico_ingreso')
            ->cursor() as $s) {

            $doc = Identidad::documentoCruzable($s->identificador_unico);

            if ($doc === null || ! isset($porDocumento[$doc])) {
                continue;
            }

            $cambios = [];
            $g1 = $porDocumento[$doc];

            // ── nivel paciente ──
            if (blank($s->asegurador) && filled($g1->eapb)) {
                $cambios['asegurador'] = mb_substr($g1->eapb, 0, 255);
            }

            if (blank($s->municipio) && filled($g1->municipio_nombre)) {
                $cambios['municipio'] = mb_substr($g1->municipio_nombre, 0, 150);
            }

            if ($cambios !== []) {
                $pacientes++;
            }

            // ── nivel atencion: hay que saber en que episodio fue la muestra ──
            $anclaje = $resolvedor->anclar($s->identificador_unico, $s->fecha_toma_muestra);

            if ($anclaje['estado'] === 'resuelto' && isset($episodios[$anclaje['episodio']])) {
                $e = $episodios[$anclaje['episodio']];
                $atenciones++;
                $toma = substr((string) $s->fecha_toma_muestra, 0, 10);

                // El servicio DONDE ESTABA EL PACIENTE EL DIA DE LA TOMA, no el
                // ultimo de la atencion. No es lo mismo: se midio que en 663
                // episodios el servicio de ingreso es distinto del final. Si se
                // usara el ultimo, una muestra tomada en urgencias el dia 2
                // quedaria contada en la UCI a la que paso el dia 3, y la pagina
                // agrupa las tasas por este campo.
                if (blank($s->ubicacion)) {
                    $servicio = self::servicioEnLaFecha($anclaje['episodio'], $toma);

                    if ($servicio !== null) {
                        $cambios['ubicacion'] = Estandarizador::aplicar(
                            Estandarizador::SERVICIO,
                            $servicio
                        );
                    }
                }

                // fecha_desde NO sirve como fecha de ingreso: es el minimo de
                // todas las fechas vistas, incluidos diagnosticos que pueden ser
                // ambulatorios (se midio: 103 episodios la tienen hasta 6 dias
                // antes del ingreso real). Y este campo alimenta
                // dias_estancia_previos_infeccion, o sea el criterio de 48 h que
                // decide si una infeccion es intrahospitalaria. Solo se escribe
                // cuando el episodio tiene movimientos, usando la entrada real.
                if ($s->fecha_ingreso_hosp === null) {
                    $ingreso = self::ingresoReal($anclaje['episodio']);

                    if ($ingreso !== null) {
                        $cambios['fecha_ingreso_hosp'] = $ingreso;
                    }
                }

                // 'egreso' NO se escribe desde Servinte. Es el estado vital del
                // paciente (VIVO / MUERTO / N/A en el formulario; hoy hay 144
                // VIVO y 101 MUERTO en la base), no una fecha. Servinte solo
                // trae la FECHA de egreso, que es otra cosa: escribirla ahi
                // borraria el desenlace del paciente.

                if (blank($s->diagnostico_ingreso) && isset($dxIngreso[$anclaje['episodio']])) {
                    $cambios['diagnostico_ingreso'] = mb_substr($dxIngreso[$anclaje['episodio']], 0, 500);
                }
            }

            if ($cambios === []) {
                continue;
            }

            foreach (array_keys($cambios) as $campo) {
                $campos[$campo]++;
            }

            DB::table('seguimiento_microbiologico')->where('id', $s->id)->update($cambios);
        }

        if ($atenciones === 0) {
            // Antes este aviso remitia a servintec_resoluciones, pero esa tabla
            // solo la escribe el comando servintec:cruzar: desde la pagina
            // habria mostrado los motivos de un extracto anterior.
            $avisos[] = 'Ninguna muestra se pudo amarrar a una atencion del extracto, asi que '
                .'el servicio, la fecha de ingreso y el diagnostico de ingreso no se llenaron. '
                .'Hace falta un extracto que cubra la fecha de las muestras. Para ver el motivo '
                .'de cada muestra, una por una, corre: php artisan servintec:cruzar';
        }

        $avisos[] = 'Microbiologia (tipo de muestra, microorganismo, cultivo y sensibilidad) no '
            .'viene en el extracto de Servinte: ninguna de sus seis hojas la trae. Esos campos '
            .'siguen llegando del archivo de Epicenter.';

        return [
            'pacientes'  => $pacientes,
            'atenciones' => $atenciones,
            'campos'     => $campos,
            'avisos'     => $avisos,
        ];
    }

    /**
     * Servicio donde estaba el paciente en una fecha dada, segun los
     * movimientos de la atencion.
     *
     * La hoja Grupo2 trae fecha_entrada y fecha_salida de cada movimiento, asi
     * que el servicio en la fecha de la toma es calculable. Devuelve null si
     * ningun movimiento cubre esa fecha: entonces no se escribe nada, que es
     * mejor que escribir el servicio equivocado.
     */
    private static function servicioEnLaFecha(string $episodio, string $fecha): ?string
    {
        if ($fecha === '') {
            return null;
        }

        return DB::table('servintec_grupo2')
            ->where('episodio', $episodio)
            ->whereNotNull('servicio_nombre')
            ->whereRaw('DATE(fecha_entrada) <= ?', [$fecha])
            ->where(function ($q) use ($fecha) {
                $q->whereNull('fecha_salida')   // seguia ahi
                  ->orWhereRaw('DATE(fecha_salida) >= ?', [$fecha]);
            })
            ->orderByDesc('secuencia')
            ->value('servicio_nombre');
    }

    /**
     * Fecha de ingreso REAL de la atencion: la entrada del primer movimiento.
     *
     * Devuelve null si la atencion no tiene movimientos registrados (el 83 %
     * del extracto). En ese caso no hay fecha de ingreso que valga: la que
     * trae el consolidado es el minimo de diagnosticos u ordenes, que no es
     * un ingreso hospitalario.
     */
    private static function ingresoReal(string $episodio): ?string
    {
        $fecha = DB::table('servintec_grupo2')
            ->where('episodio', $episodio)
            ->whereNotNull('fecha_entrada')
            ->min('fecha_entrada');

        return $fecha === null ? null : substr((string) $fecha, 0, 10);
    }

    /** Diagnostico de ingreso por episodio. @return array<string,string> */
    private static function diagnosticoDeIngresoPorEpisodio(): array
    {
        $mapa = [];

        DB::table('servintec_cie10')
            ->select('episodio', 'cie10', 'nombre')
            ->where('dx_ingreso', true)
            ->whereNotNull('nombre')
            ->orderBy('episodio')
            ->orderBy('sec_dx')
            ->chunk(5000, function ($filas) use (&$mapa) {
                foreach ($filas as $f) {
                    $mapa[$f->episodio] ??= trim($f->cie10.' '.$f->nombre);
                }
            });

        return $mapa;
    }

    /** Ventana y servicio por episodio. @return array<string,object> */
    private static function ventanaPorEpisodio(): array
    {
        $mapa = [];

        DB::table('servintec_episodios')
            ->select('episodio', 'servicio_actual', 'fecha_desde', 'fecha_egreso')
            ->orderBy('episodio')
            ->chunk(5000, function ($filas) use (&$mapa) {
                foreach ($filas as $f) {
                    $mapa[$f->episodio] = $f;
                }
            });

        return $mapa;
    }

    // ── el diccionario de antimicrobianos ───────────────────────────────

    /**
     * Principios activos con los que se decide que item es antibiotico.
     *
     * Base: la lista empotrada, que sobrevive a que se vacie la base. Se le
     * suma lo que haya en deta_procedimientos, para que un antimicrobiano
     * nuevo que el equipo empiece a registrar tambien se reconozca sin tocar
     * el codigo.
     *
     * @return array<string>
     */
    private static function principiosConocidos(): array
    {
        $delHistorial = DB::table('deta_procedimientos')
            ->whereNotNull('Antimicrobiano')
            ->where('Antimicrobiano', '<>', '')
            ->distinct()
            ->pluck('Antimicrobiano')
            ->map(fn ($n) => self::principio($n))
            ->filter()
            ->all();

        return array_values(array_unique(array_merge(
            array_keys(self::ANTIMICROBIANOS),
            $delHistorial
        )));
    }

    /**
     * Nombre con el que se guarda el antibiotico en deta_procedimientos.
     *
     * Devuelve el nombre canonico del hospital (CEFAZOLINA) y no el nombre
     * comercial del extracto (Cefazolina x 1 gr Vial), porque es el valor por
     * el que se agrupan los cursos de tratamiento. Si el principio no esta en
     * la lista, se usa su version en mayusculas.
     */
    private static function nombreCanonico(?string $nombreItem): string
    {
        $p = self::principio($nombreItem);

        return self::ANTIMICROBIANOS[$p] ?? mb_strtoupper($p);
    }

    /**
     * Primera palabra significativa del nombre comercial, que en la practica
     * es el principio activo: "Cefazolina x 1 gr Vial" -> "cefazolina".
     */
    private static function principio(?string $nombre): string
    {
        $limpio = Str::ascii(mb_strtolower(trim((string) $nombre)));
        $limpio = preg_replace('/[^a-z0-9]+/', ' ', $limpio) ?? '';
        $partes = explode(' ', trim(preg_replace('/\s+/', ' ', $limpio) ?? ''));

        return $partes[0] ?? '';
    }

    // ── datos de apoyo, una consulta por cosa ───────────────────────────

    /** Identidad y estancia por episodio. @return array<string,object> */
    private static function identidadPorEpisodio(): array
    {
        $mapa = [];

        DB::table('servintec_grupo1 as g')
            ->leftJoin('servintec_episodios as e', 'e.episodio', '=', 'g.episodio')
            ->select('g.episodio', 'g.historia', 'g.numero_documento', 'g.tipo_documento',
                     'g.sexo', 'g.fecha_nacimiento', 'g.eapb',
                     'e.servicio_actual as servicio', 'e.fecha_desde')
            ->orderBy('g.episodio')
            ->chunk(5000, function ($filas) use (&$mapa) {
                foreach ($filas as $f) {
                    $mapa[$f->episodio] = $f;
                }
            });

        return $mapa;
    }

    /**
     * Un diagnostico por episodio: el principal si existe, si no el de
     * ingreso, si no el primero.
     *
     * @return array<string,object>
     */
    private static function diagnosticoPorEpisodio(): array
    {
        $mapa = [];

        DB::table('servintec_cie10')
            ->select('episodio', 'cie10', 'nombre', 'dx_principal', 'dx_ingreso')
            ->whereNotNull('cie10')
            ->orderBy('episodio')
            ->orderByDesc('dx_principal')
            ->orderByDesc('dx_ingreso')
            ->orderBy('sec_dx')
            ->chunk(5000, function ($filas) use (&$mapa) {
                foreach ($filas as $f) {
                    // El primero que llega de cada episodio gana, y el orden
                    // de la consulta ya pone adelante el principal.
                    $mapa[$f->episodio] ??= $f;
                }
            });

        return $mapa;
    }

    /**
     * Dias de antibiotico por (episodio, item): dias DISTINTOS con orden.
     *
     * No se usa la columna 'duracion' del extracto a proposito: su valor
     * dominante es '24HORAS', que es la vigencia de la orden medica (se
     * renueva cada dia), no los dias de tratamiento. Contar dias distintos
     * con orden del mismo medicamento si da el dato real.
     *
     * @return array<string,int>
     */
    private static function diasDeAntibiotico(): array
    {
        $mapa = [];

        foreach (DB::table('servintec_medicamentos')
            ->select('episodio', 'codigo_item', DB::raw('COUNT(DISTINCT DATE(fecha_orden)) AS dias'))
            ->whereNotNull('fecha_orden')
            ->groupBy('episodio', 'codigo_item')
            ->cursor() as $f) {
            $mapa[$f->episodio.'|'.$f->codigo_item] = (int) $f->dias;
        }

        return $mapa;
    }

    private static function edad(?string $nacimiento, ?string $fecha): ?int
    {
        if (empty($nacimiento) || empty($fecha)) {
            return null;
        }

        try {
            $n = new \DateTimeImmutable(substr($nacimiento, 0, 10));
            $f = new \DateTimeImmutable(substr($fecha, 0, 10));
        } catch (Throwable) {
            return null;
        }

        if ($f < $n) {
            return null;
        }

        // Con diff y no con una division por "segundos de un ano medio": esa
        // cuenta se equivoca en un ano justo el dia del cumpleanos y en los
        // bisiestos.
        return (int) $n->diff($f)->y;
    }

    /**
     * Llave de una administracion de antibiotico, para no repetirla: atencion,
     * antibiotico, fecha y dosis. Dos dosis iguales del mismo antibiotico el
     * mismo dia en la misma atencion son la misma orden.
     */
    private static function llaveDosis(?string $episodio, ?string $antimicrobiano,
                                       ?string $fecha, ?string $cantidad): string
    {
        return implode('|', [
            trim((string) $episodio),
            mb_strtoupper(trim((string) $antimicrobiano)),
            substr((string) $fecha, 0, 10),
            mb_strtoupper(trim((string) $cantidad)),
        ]);
    }

    private static function recortar(?string $valor, int $largo): ?string
    {
        $texto = trim((string) ($valor ?? ''));

        return $texto === '' ? null : mb_substr($texto, 0, $largo);
    }
}
