<?php

namespace App\Support;

use App\Models\Paciente;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * La base única de pacientes. Un paciente nace con el primer archivo que lo
 * traiga, sea microbiología o PROA, y el otro lo completa.
 *
 * CÓMO SE RECONOCE
 * Solo por documento: primero tal como está escrito y después normalizado (sin
 * puntos ni ceros a la izquierda). La historia clínica no sirve para cruzar:
 * se midió que une a personas con documentos distintos.
 *
 * QUÉ DATO MANDA
 * El resultado es el mismo sin importar qué archivo se suba primero:
 *   - nombre, sexo y nacimiento: los de microbiología; PROA llena lo que falte.
 *   - historia clínica y tipo de documento: PROA llena lo que falte.
 *   - asegurador: el de la orden de PROA más reciente.
 */
class MaestroPacientes
{
    /** Valores de sexo que cuentan como «sin dato». */
    private const SEXO_SIN_DATO = ['', 'SIN ESPECIFICAR'];

    /** @var array<string|int, int>|null documento tal como está guardado => id */
    private ?array $exactos = null;

    /** @var array<string|int, int> documento normalizado => id */
    private array $normalizados = [];

    /** @var array<int, Paciente> */
    private array $cargados = [];

    /** @var string[] lo que conviene que revise una persona */
    private array $avisos = [];

    private int $creados = 0;

    /** Un solo paciente, sin cargar el índice si el documento está escrito igual. */
    public static function porDocumento(string $documento): ?Paciente
    {
        return Paciente::where('identificador_unico', $documento)->first() ?? (new self())->buscar($documento);
    }

    /**
     * Borra los pacientes que solo existían por PROA y se quedaron sin órdenes
     * ni muestras. Los que creó Servinte sin ninguna de las dos se conservan.
     *
     * @return int  Pacientes borrados.
     */
    private static function quitarSinDatos(): int
    {
        return Paciente::where('origen', 'proa')->doesntHave('dosis')->doesntHave('seguimientos')->delete();
    }

    public function buscar(?string $documento): ?Paciente
    {
        $documento = trim((string) $documento);
        if ($documento === '') {
            return null;
        }

        $this->indexar();
        $id = $this->exactos[mb_strtoupper($documento)]
            ?? $this->normalizados[(string) Identidad::documentoCruzable($documento)]
            ?? null;

        return $id === null ? null : $this->cargados[$id] ??= Paciente::find($id);
    }

    /**
     * Crea o completa un paciente con lo que trae microbiología. Un dato vacío
     * nunca borra el que ya se conocía.
     *
     * @param  array<string, mixed>  $datos
     */
    public function desdeMicrobiologia(array $datos): Paciente
    {
        $paciente = $this->buscar($datos['identificador_unico'])
            ?? new Paciente(['identificador_unico' => $datos['identificador_unico']]);

        $this->avisarSiParecenDistintos($paciente, $datos);

        foreach (['nombre', 'id_historia', 'codigo_lis', 'fecha_nacimiento', 'sexo'] as $campo) {
            $valor = $datos[$campo] ?? null;

            if (self::vacio($campo, $valor) && ! self::vacio($campo, $paciente->{$campo})) {
                continue;
            }

            $paciente->{$campo} = $valor;
        }

        return $this->guardar($paciente);
    }

    /**
     * Crea o completa un paciente con lo que trae una orden de PROA.
     *
     * @param  array<string, mixed>  $dosis  como la entrega ArchivoProaTxt
     */
    public function desdeProa(array $dosis): Paciente
    {
        $datos = [
            'nombre'              => $dosis['nombre'],
            'id_historia'         => $dosis['historia'],
            'tipo_identificacion' => $dosis['tipo_documento'],
            'sexo'                => $dosis['sexo'],
            'fecha_nacimiento'    => $dosis['nacimiento'],
        ];

        $paciente = $this->buscar($dosis['documento'])
            ?? new Paciente(['identificador_unico' => $dosis['documento'], 'origen' => 'proa']);

        $this->avisarSiParecenDistintos($paciente, $datos);

        if (filled($paciente->id_historia) && $datos['id_historia'] !== null
            && Identidad::historia($paciente->id_historia) !== Identidad::historia($datos['id_historia'])) {
            $this->avisos[] = "Documento {$dosis['documento']}: el archivo trae la historia clínica {$datos['id_historia']} "
                . "y el paciente ya tenía la {$paciente->id_historia}. Se conservó la que tenía.";
        }

        foreach ($datos as $campo => $valor) {
            if (self::vacio($campo, $paciente->{$campo}) && ! self::vacio($campo, $valor)) {
                $paciente->{$campo} = $valor;
            }
        }

        // La EPS sí cambia con el tiempo: manda la de la orden más reciente.
        $fecha = self::fechaUtil($dosis['fecha'], $dosis['ingreso'] ?? null);
        $corte = max((string) $paciente->proa_corte?->format('Y-m-d'), (string) $paciente->servinte_corte?->format('Y-m-d'));
        if ($dosis['eps'] !== null && $fecha !== null && (blank($paciente->asegurador) || $fecha >= $corte)) {
            $paciente->asegurador = $dosis['eps'];
            $paciente->proa_corte = $fecha;
        }

        return $this->guardar($paciente);
    }

    /** Pacientes que no existían y creó esta importación. */
    public function creados(): int
    {
        return $this->creados;
    }

    /** @return string[] */
    public function avisos(): array
    {
        return array_values(array_unique($this->avisos));
    }

    /**
     * ¿El asegurador del paciente lo dio PROA? Ese es el de su última
     * hospitalización y no se puede copiar a una muestra de otra época.
     */
    public static function aseguradorEsDeProa(object $paciente): bool
    {
        $proa = $paciente->proa_corte ?? null;

        return $proa !== null
            && (($paciente->servinte_corte ?? null) === null || Carbon::parse($proa) >= Carbon::parse($paciente->servinte_corte));
    }

    /**
     * Une a su paciente las órdenes de PROA que todavía no lo tienen. Hace falta
     * cuando el paciente se crea después que la orden.
     *
     * @return int  Órdenes que quedaron unidas.
     */
    public static function vincularDosis(): int
    {
        $sueltas = fn () => DB::table('deta_procedimientos')->whereNull('paciente_id');
        $conDocumento = fn () => $sueltas()->whereNotNull('Num_Ident')->where('Num_Ident', '<>', '');

        $n = $conDocumento()
            ->whereExists(fn ($q) => $q->selectRaw('1')->from('pacientes')
                ->whereColumn('pacientes.identificador_unico', 'deta_procedimientos.Num_Ident'))
            ->update(['paciente_id' => DB::raw(
                '(SELECT p.id FROM pacientes p WHERE p.identificador_unico = deta_procedimientos.Num_Ident)'
            )]);

        // El mismo documento escrito distinto («01.234» y «1234»).
        $maestro = new self();
        foreach ($conDocumento()->distinct()->pluck('Num_Ident') as $documento) {
            $id = $maestro->idPorNormalizado($documento);
            if ($id !== null) {
                $n += $sueltas()->where('Num_Ident', $documento)->update(['paciente_id' => $id]);
            }
        }

        // Sin documento solo queda la historia: se usa si es de un único paciente.
        $historias = $sueltas()->where(fn ($q) => $q->whereNull('Num_Ident')->orWhere('Num_Ident', ''))
            ->where('Hist_Clinica', '>', 0)->distinct()->pluck('Hist_Clinica');
        foreach ($historias as $historia) {
            $ids = DB::table('pacientes')->where('id_historia', (string) $historia)->limit(2)->pluck('id');
            if ($ids->count() === 1) {
                $n += $sueltas()->where(fn ($q) => $q->whereNull('Num_Ident')->orWhere('Num_Ident', ''))
                    ->where('Hist_Clinica', $historia)->update(['paciente_id' => $ids->first()]);
            }
        }

        return $n;
    }

    /**
     * Lo que hay que rehacer cuando se borran órdenes: los pacientes que solo
     * existían por ellas se van, y los demás pierden la EPS, la fecha de ingreso
     * y la intervención que salían de una orden que ya no está. Si PROA había
     * reemplazado una EPS de Servinte, esa vuelve al aplicar el extracto.
     *
     * @param  int[]  $pacientes  los que tenían esas órdenes
     * @return int  Pacientes borrados.
     */
    public static function trasBorrarOrdenes(array $pacientes): int
    {
        $borrados = self::quitarSinDatos();

        foreach (array_chunk($pacientes, 500) as $ids) {
            $dosis = DB::table('deta_procedimientos')->whereIn('paciente_id', $ids)
                ->whereNotNull('Nom_Eps')->where('Nom_Eps', '<>', '')->orderBy('id')
                ->get(['paciente_id', 'Nom_Eps', 'Fec_Sumistro', 'F_Ingreso'])->groupBy('paciente_id');

            foreach (Paciente::whereIn('id', $ids)->whereNotNull('proa_corte')->get() as $p) {
                $vigente = null;
                foreach ($dosis->get($p->id, []) as $d) {
                    $fecha = self::fechaUtil($d->Fec_Sumistro, $d->F_Ingreso);
                    if ($fecha !== null && $fecha >= ($vigente['fecha'] ?? '')) {
                        $vigente = ['fecha' => $fecha, 'eps' => $d->Nom_Eps];
                    }
                }

                if (self::aseguradorEsDeProa($p)) {
                    $p->asegurador = $vigente['eps'] ?? null;
                }
                $p->proa_corte = $vigente['fecha'] ?? null;
                $p->save();
            }
        }

        CruceFechas::completarMuestras($pacientes);
        ReflejoProa::dePacientes($pacientes);

        return $borrados;
    }

    /**
     * Fecha de una orden para saber cuál es la más reciente. Una del futuro o de
     * antes de 2000 es un error de digitación: se usa la de ingreso.
     */
    private static function fechaUtil(?string $orden, ?string $ingreso): ?string
    {
        foreach ([$orden, $ingreso] as $fecha) {
            $fecha = substr((string) $fecha, 0, 10);
            if ($fecha >= '2000-01-01' && $fecha <= Carbon::today()->format('Y-m-d')) {
                return $fecha;
            }
        }

        return null;
    }

    private function idPorNormalizado(?string $documento): ?int
    {
        $this->indexar();

        return $this->normalizados[(string) Identidad::documentoCruzable($documento)] ?? null;
    }

    private function guardar(Paciente $paciente): Paciente
    {
        $nuevo = ! $paciente->exists;

        if ($nuevo || $paciente->isDirty()) {
            $paciente->save();
        }
        $this->creados += (int) $nuevo;

        $this->cargados[$paciente->id] = $paciente;
        $this->anotar($paciente->identificador_unico, $paciente->id);

        return $paciente;
    }

    private function indexar(): void
    {
        if ($this->exactos !== null) {
            return;
        }

        $this->exactos = [];
        DB::table('pacientes')->whereNotNull('identificador_unico')->orderBy('id')
            ->select('id', 'identificador_unico')
            ->each(fn ($p) => $this->anotar($p->identificador_unico, $p->id), 5000);
    }

    private function anotar(?string $documento, int $id): void
    {
        $this->indexar();
        $this->exactos[mb_strtoupper(trim((string) $documento))] ??= $id;

        $normalizado = Identidad::documentoCruzable($documento);
        if ($normalizado !== null) {
            $this->normalizados[$normalizado] ??= $id;
        }
    }

    /**
     * Mismo documento, pero ni un nombre o apellido en común y otra fecha de
     * nacimiento: casi siempre es un documento mal digitado. Se avisa; no se
     * separa, porque el documento es lo único que identifica al paciente.
     */
    private function avisarSiParecenDistintos(Paciente $paciente, array $datos): void
    {
        if (! $paciente->exists || blank($paciente->nombre) || blank($datos['nombre'] ?? null)
            || $paciente->fecha_nacimiento === null || blank($datos['fecha_nacimiento'] ?? null)) {
            return;
        }

        $palabras = fn (string $nombre) => array_filter(
            explode(' ', preg_replace('/[^A-Z]+/', ' ', Str::ascii(mb_strtoupper($nombre)))),
            fn ($p) => strlen($p) > 2
        );

        if ($paciente->fecha_nacimiento->format('Y-m-d') !== $datos['fecha_nacimiento']
            && array_intersect($palabras($paciente->nombre), $palabras($datos['nombre'])) === []) {
            $this->avisos[] = "Documento {$paciente->identificador_unico}: el nombre y la fecha de nacimiento del archivo "
                . 'no se parecen a los del paciente que ya existe. Revisa si el documento está bien.';
        }
    }

    private static function vacio(string $campo, mixed $valor): bool
    {
        if ($valor instanceof \DateTimeInterface) {
            return false;
        }

        $texto = mb_strtoupper(trim((string) $valor));

        return $campo === 'sexo' ? in_array($texto, self::SEXO_SIN_DATO, true) : $texto === '';
    }
}
