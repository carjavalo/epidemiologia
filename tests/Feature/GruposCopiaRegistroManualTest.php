<?php

namespace Tests\Feature;

use App\Models\EpidemiologiaRegistro;
use App\Models\IndicadorCierre;
use App\Models\IndicadorMensual;
use App\Models\IndicadorSala;
use App\Models\Microorganismo;
use App\Models\Paciente;
use App\Models\Servicio;
use App\Models\ServicioGrupo;
use App\Models\User;
use App\Support\Estandarizador;
use App\Support\GruposServicio;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\ConTablasDeProa;
use Tests\TestCase;

/**
 * Pedido del comité (dic-2026): grupos de servicios con color, copiar la
 * captura de un mes al siguiente, registro manual de paciente y caso, y aviso
 * de microorganismo tóxico.
 *
 * Como en las demás pruebas, se migra solo lo necesario y la tabla de
 * muestras se crea con las columnas que estas funciones tocan.
 */
class GruposCopiaRegistroManualTest extends TestCase
{
    use ConTablasDeProa;

    protected function setUp(): void
    {
        parent::setUp();

        if (! Schema::hasTable('seguimiento_microbiologico')) {
            Schema::create('seguimiento_microbiologico', function (Blueprint $t) {
                $t->id();
                $t->unsignedBigInteger('paciente_id')->nullable();
                $t->unsignedBigInteger('caso_id')->nullable();
                $t->string('tipo_id', 50)->nullable();
                $t->string('nombre', 255)->nullable();
                $t->string('identificador_unico', 100)->nullable();
                $t->string('id_historia', 50)->nullable();
                $t->date('fecha_nacimiento')->nullable();
                $t->string('sexo', 20)->nullable();
                $t->string('asegurador', 255)->nullable();
                $t->string('tipo_muestra', 150)->nullable();
                $t->string('n_reporte', 60)->nullable();
                $t->string('sede', 150)->nullable();
                $t->string('ubicacion', 150)->nullable();
                $t->dateTime('fecha_toma_muestra')->nullable();
                $t->string('microorganismo', 255)->nullable();
                $t->string('cultivo_num', 20)->nullable();
                $t->text('sensibles')->nullable();
                $t->text('intermedios')->nullable();
                $t->text('resistentes')->nullable();
                $t->string('marcadores_resistencia', 500)->nullable();
                $t->string('sitio', 255)->nullable();
                $t->string('tipo', 5)->nullable();
                $t->string('clasificacion', 5)->nullable();
                $t->string('clasificacion_texto', 100)->nullable();
                $t->date('fecha_dx_infeccion')->nullable();
                $t->timestamps();
            });
            Schema::create('casos_microorganismo', function (Blueprint $t) {
                $t->id();
                $t->unsignedBigInteger('paciente_id')->nullable();
                $t->timestamps();
            });
        }

        $this->artisan('migrate', [
            '--path' => [
                'database/migrations/0001_01_01_000000_create_users_table.php',
                'database/migrations/2026_09_23_000001_create_servicios_table.php',
                'database/migrations/2026_09_23_000002_create_equivalencias_table.php',
                'database/migrations/2026_12_21_000001_create_servicio_grupos_table.php',
                'database/migrations/2025_08_06_151837_create_microorganismos_table.php',
                'database/migrations/2026_12_21_000002_add_toxico_to_microorganismos_table.php',
                'database/migrations/2026_05_27_000002_create_pacientes_table.php',
                'database/migrations/2026_10_22_000004_separar_codigo_lis_de_historia_clinica.php',
                'database/migrations/2026_11_30_000001_add_complementarios_servinte_to_pacientes.php',
                'database/migrations/2026_06_30_000001_create_actividades_table.php',
                'database/migrations/2026_12_17_000001_create_indicadores_tables.php',
            ],
        ])->assertSuccessful();

        $this->crearTablasDeProa();

        Schema::table('users', function (Blueprint $t) {
            if (! Schema::hasColumn('users', 'rol')) {
                $t->string('rol', 30)->nullable();
            }
            if (! Schema::hasColumn('users', 'puede_editar_epidemiologia')) {
                $t->boolean('puede_editar_epidemiologia')->default(false);
            }
        });

        DB::table('seguimiento_microbiologico')->delete();
        Estandarizador::olvidarCache();
    }

    private function entrar(bool $admin = false, bool $editaEpi = false): User
    {
        $id = DB::table('users')->insertGetId([
            'name' => 'Prueba', 'email' => uniqid() . '@example.test', 'password' => 'x',
            'rol' => $admin ? User::ROL_ADMIN : User::ROL_BASICO,
            'puede_editar_epidemiologia' => $editaEpi,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $usuario = User::find($id);
        $this->actingAs($usuario);

        return $usuario;
    }

    // ── Grupos de servicios ─────────────────────────────────────────────

    public function test_la_migracion_crea_los_seis_grupos_con_sus_colores(): void
    {
        $this->assertSame(6, ServicioGrupo::count());
        $this->assertSame('#FFF2CC', ServicioGrupo::where('nombre', 'UCI ADULTO')->value('color'));
        $this->assertSame('#65A2DD', ServicioGrupo::where('nombre', 'CONSULTORIOS CARTAGO')->value('color'));

        $uci = ServicioGrupo::where('nombre', 'UCI ADULTO')->first();
        $this->assertSame(9, $uci->servicios()->count());
        $this->assertSame('HOSPITALIZACION ADULTO', Servicio::where('nombre', 'Unidad de Quemados')->first()->grupo->nombre);

        // Correr la siembra otra vez no duplica ni reasigna.
        $resumen = GruposServicio::sembrar();
        $this->assertSame(0, $resumen['grupos']);
        $this->assertSame(0, $resumen['asignados']);
    }

    public function test_los_servicios_que_solo_comparten_color_no_reciben_nombre_de_grupo(): void
    {
        $sinNombre = ServicioGrupo::whereNull('nombre')->orderBy('orden')->get();
        $this->assertSame(['#C27BA0', '#EAD1DC'], $sinNombre->pluck('color')->all());

        // En vez de un nombre inventado se muestran sus servicios.
        $this->assertSame('CIPAF UCIM, Sala de Recién Nacidos UCIM', $sinNombre[0]->etiqueta());
        $this->assertSame('Ana Frank, Anhelo de Vida y 4 más', $sinNombre[1]->etiqueta());
        $this->assertStringContainsString('Pediatría Urgencias', $sinNombre[1]->etiqueta(null));
        $this->assertSame('UCI ADULTO', ServicioGrupo::firstWhere('nombre', 'UCI ADULTO')->etiqueta());
    }

    public function test_el_admin_deja_un_grupo_sin_nombre(): void
    {
        $this->entrar(admin: true);
        $grupo = ServicioGrupo::firstWhere('nombre', 'UCI PEDIATRICA');

        $this->put(route('servicio-grupos.update', $grupo), ['nombre' => ' ', 'color' => '#B6D7A8'])
            ->assertSessionHasNoErrors()->assertRedirect();
        $this->assertNull($grupo->fresh()->nombre);

        $this->post(route('servicio-grupos.store'), ['nombre' => '', 'color' => '#123456'])->assertSessionHasNoErrors();
        $this->assertSame('Sin nombre (#123456)', ServicioGrupo::firstWhere('color', '#123456')->etiqueta());
    }

    public function test_el_alias_ucep_cae_en_el_servicio_del_catalogo(): void
    {
        Servicio::query()->delete();
        ServicioGrupo::query()->delete();
        Servicio::create(['nombre' => 'UCEP (Unidad Cuidado Especial Pediátrico)']);

        $resumen = GruposServicio::sembrar();

        $this->assertNotContains('UCEP', $resumen['creados']);
        $this->assertSame('#EAD1DC',
            Servicio::where('nombre', 'UCEP (Unidad Cuidado Especial Pediátrico)')->first()->grupo->color);
    }

    public function test_la_ubicacion_cruda_encuentra_su_grupo_por_la_equivalencia(): void
    {
        DB::table('equivalencias')->insert([
            'catalogo' => Estandarizador::SERVICIO, 'texto_crudo' => 'UNIDAD CUIDADO ESPECIAL PISO 2',
            'clave' => Estandarizador::clave('UNIDAD CUIDADO ESPECIAL PISO 2'), 'valor' => 'UCE',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        Estandarizador::olvidarCache();

        $grupos = GruposServicio::deUbicaciones(['UNIDAD CUIDADO ESPECIAL PISO 2', 'uci  2', 'Servicio sin grupo']);

        $this->assertSame('HOSPITALIZACION ADULTO', $grupos['UNIDAD CUIDADO ESPECIAL PISO 2']->nombre);
        $this->assertSame('UCI ADULTO', $grupos['uci  2']->nombre);
        $this->assertArrayNotHasKey('Servicio sin grupo', $grupos);
    }

    public function test_el_texto_se_lee_sobre_el_color_del_grupo(): void
    {
        $this->assertSame('#1f2937', ServicioGrupo::textoSobre('#FFF2CC'));
        $this->assertSame('#1f2937', ServicioGrupo::textoSobre('#65A2DD'));
        $this->assertSame('#ffffff', ServicioGrupo::textoSobre('#2A377E'));
        // Los colores muy claros llevan un borde más oscuro del mismo tono; los
        // demás, el color exacto. El fondo es el mismo color al 15 %.
        $this->assertSame('#DFC164', ServicioGrupo::bordeDe('#FFF2CC'));
        $this->assertSame('#65A2DD', ServicioGrupo::bordeDe('#65A2DD'));
        $this->assertSame(
            '--tile-bg:#FFF2CC;--tile-borde:#DFC164;--tile-suave:#FFF2CC26;--tile-fg:#1f2937;',
            (new ServicioGrupo(['color' => '#fff2cc']))->estiloBloque()
        );
    }

    public function test_el_admin_cambia_el_color_y_asigna_el_grupo_de_un_servicio(): void
    {
        $this->entrar(admin: true);
        $grupo = ServicioGrupo::where('nombre', 'UCI PEDIATRICA')->first();

        $this->put(route('servicio-grupos.update', $grupo), ['nombre' => 'UCI PEDIATRICA', 'color' => '#aabbcc'])
            ->assertRedirect();
        $this->assertSame('#AABBCC', $grupo->fresh()->color);

        $servicio = Servicio::create(['nombre' => 'Sala nueva']);
        $this->put(route('servicios.update', $servicio), ['nombre' => 'Sala nueva', 'grupo_id' => $grupo->id])
            ->assertRedirect(route('servicios.index'));
        $this->assertSame($grupo->id, $servicio->fresh()->grupo_id);

        $this->put(route('servicios.update', $servicio), ['nombre' => 'Sala nueva', 'grupo_id' => ''])
            ->assertRedirect(route('servicios.index'));
        $this->assertNull($servicio->fresh()->grupo_id);
    }

    public function test_desde_el_grupo_se_agregan_y_quitan_varios_servicios(): void
    {
        $this->entrar(admin: true);
        $this->post(route('servicio-grupos.store'), ['nombre' => 'Grupo de prueba', 'color' => '#123456'])
            ->assertSessionHas('abrir_grupo', ServicioGrupo::firstWhere('nombre', 'Grupo de prueba')->id);
        $grupo = ServicioGrupo::firstWhere('nombre', 'Grupo de prueba');
        $uci = ServicioGrupo::firstWhere('nombre', 'UCI ADULTO');
        $a = Servicio::create(['nombre' => 'Sala de prueba A']);
        $b = Servicio::create(['nombre' => 'Sala de prueba B']);
        $deUci = Servicio::firstWhere('nombre', 'UCI 2');
        $suyos = fn (ServicioGrupo $g) => $g->servicios()->pluck('nombre')->all();
        $guardar = fn (array $datos) => $this->put(route('servicio-grupos.servicios', $grupo), $datos)
            ->assertRedirect(route('servicios.index', ['vista' => 'grupos']));

        // Uno que estaba en otro grupo se cambia a este.
        $guardar(['agregar' => [$a->id, $b->id, $deUci->id]])->assertSessionHas('success', 'Grupo «Grupo de prueba»: 3 servicio(s) agregado(s).');
        $this->assertSame(['Sala de prueba A', 'Sala de prueba B', 'UCI 2'], $suyos($grupo));
        $this->assertNotContains('UCI 2', $suyos($uci));

        // Solo se quita lo que sigue en el grupo: B ya lo movió otra persona.
        $b->update(['grupo_id' => $uci->id]);
        $guardar(['quitar' => [$a->id, $b->id], 'agregar' => [$deUci->id, 999999]])->assertSessionHas('success', 'Grupo «Grupo de prueba»: 1 servicio(s) quitado(s).');
        $this->assertSame(['UCI 2'], $suyos($grupo));
        $this->assertNull($a->fresh()->grupo_id);
        $this->assertSame($uci->id, $b->fresh()->grupo_id);

        $guardar([])->assertSessionHas('success', 'Grupo «Grupo de prueba»: no hubo cambios.');
        $this->put(route('servicio-grupos.servicios', $grupo), ['agregar' => ['x']])->assertSessionHasErrors('agregar.0');

        // Con el nombre o el color sin guardar, el botón los guarda y vuelve a abrir la lista.
        $this->put(route('servicio-grupos.update', $grupo), ['nombre' => 'Otro nombre', 'color' => '#654321', 'abrir_servicios' => '1'])
            ->assertSessionHas('abrir_grupo', $grupo->id);
        $this->assertSame(['Otro nombre', '#654321'], [$grupo->fresh()->nombre, $grupo->fresh()->color]);
        $this->put(route('servicio-grupos.update', $grupo), ['nombre' => 'Otro nombre', 'color' => '#654321'])->assertSessionMissing('abrir_grupo');
    }

    public function test_un_usuario_basico_no_administra_grupos(): void
    {
        $this->entrar();
        $this->post(route('servicio-grupos.store'), ['nombre' => 'X', 'color' => '#000000'])->assertForbidden();
        $this->put(route('servicio-grupos.servicios', ServicioGrupo::first()), ['quitar' => Servicio::pluck('id')->all()])->assertForbidden();
        $this->assertSame(9, ServicioGrupo::firstWhere('nombre', 'UCI ADULTO')->servicios()->count());
    }

    // ── Copiar la captura al mes siguiente ──────────────────────────────

    private function captura(string $sala, int $anio, int $mes, int $ocupada, string $sede = 'Cali'): IndicadorMensual
    {
        return IndicadorMensual::create([
            'sala_id' => IndicadorSala::where('sede', $sede)->where('nombre', $sala)->value('id'),
            'anio' => $anio, 'mes' => $mes,
            'dias_cama_ocupada' => $ocupada, 'dias_cama_disponible' => 300, 'dias_urinario' => 20,
        ]);
    }

    public function test_copia_el_mes_al_siguiente_sin_pisar_lo_que_ya_tiene(): void
    {
        $this->entrar();
        $this->captura('UCI 2', 2026, 11, 278);
        $this->captura('UCI 3', 2026, 11, 250);
        $this->captura('UCI 3', 2026, 12, 199); // diciembre ya tenía UCI 3

        $this->post(route('indicadores.captura.copiar'), ['sede' => 'Cali', 'anio' => 2026, 'mes' => 11])
            ->assertRedirect(route('indicadores.captura', ['sede' => 'Cali', 'anio' => 2026, 'mes' => 12]))
            ->assertSessionHas('success');

        $dic = IndicadorMensual::where(['anio' => 2026, 'mes' => 12])->with('sala')->get()->keyBy(fn ($r) => $r->sala->nombre);
        $this->assertSame(278, $dic['UCI 2']->dias_cama_ocupada);
        $this->assertSame(20, $dic['UCI 2']->dias_urinario);
        $this->assertSame('copia', $dic['UCI 2']->fuente);
        $this->assertSame(199, $dic['UCI 3']->dias_cama_ocupada);

        // Con «reemplazar» sí se sobrescribe.
        $this->post(route('indicadores.captura.copiar'), ['sede' => 'Cali', 'anio' => 2026, 'mes' => 11, 'reemplazar' => 1]);
        $this->assertSame(250, $dic['UCI 3']->fresh()->dias_cama_ocupada);
    }

    public function test_diciembre_se_copia_a_enero_del_ano_siguiente_y_respeta_el_grupo(): void
    {
        $this->entrar();
        $this->captura('UCI 2', 2026, 12, 278);           // UCI adulto
        $this->captura('Médica Hombres', 2026, 12, 900);  // no es UCI

        $this->post(route('indicadores.captura.copiar'), ['sede' => 'Cali', 'anio' => 2026, 'mes' => 12, 'grupo' => 'uci_adulto'])
            ->assertRedirect(route('indicadores.captura', ['sede' => 'Cali', 'anio' => 2027, 'mes' => 1]));

        $enero = IndicadorMensual::where(['anio' => 2027, 'mes' => 1])->with('sala')->get();
        $this->assertSame(['UCI 2'], $enero->pluck('sala.nombre')->all());
    }

    public function test_no_copia_a_un_mes_cerrado(): void
    {
        $this->entrar();
        $this->captura('UCI 2', 2026, 11, 278);
        IndicadorCierre::create(['sede' => 'Cali', 'anio' => 2026, 'mes' => 12]);

        $this->from(route('indicadores.captura'))
            ->post(route('indicadores.captura.copiar'), ['sede' => 'Cali', 'anio' => 2026, 'mes' => 11])
            ->assertSessionHas('error');
        $this->assertSame(0, IndicadorMensual::where(['anio' => 2026, 'mes' => 12])->count());
    }

    // ── Registro manual de paciente y caso ──────────────────────────────

    private function datosManual(array $cambios = []): array
    {
        return array_merge([
            'identificador_unico' => '1.144.000 111', 'tipo_identificacion' => 'CC',
            'nombre' => 'perez gomez ana', 'fecha_nacimiento' => '1980-02-01', 'sexo' => 'F',
            'id_historia' => '', 'sede' => 'HOSPITAL UNIVERSITARIO DEL VALLE', 'ubicacion' => 'UCI 2',
            'fecha_toma_muestra' => '2026-12-01', 'tipo_muestra' => 'Orina', 'n_reporte' => '',
            'microorganismo' => 'Escherichia coli',
        ], $cambios);
    }

    public function test_registra_un_paciente_nuevo_y_su_caso(): void
    {
        $this->entrar(admin: true);

        $this->post(route('registro-manual.store'), $this->datosManual())
            ->assertRedirect(route('procedimientos.index'))
            ->assertSessionHas('registro_manual');

        $paciente = Paciente::where('identificador_unico', '1144000111')->firstOrFail();
        $this->assertSame('PEREZ GOMEZ ANA', $paciente->nombre);

        $muestra = EpidemiologiaRegistro::where('paciente_id', $paciente->id)->firstOrFail();
        $this->assertSame('UCI 2', $muestra->ubicacion);
        $this->assertSame('Escherichia coli', $muestra->microorganismo);
        $this->assertSame('CC', $muestra->tipo_id);
        $this->assertSame('2026-12-01', $muestra->fecha_toma_muestra->format('Y-m-d'));
        $this->assertDatabaseHas('actividades', ['referencia_tabla' => 'seguimiento_microbiologico', 'referencia_id' => $muestra->id]);
    }

    public function test_un_paciente_existente_conserva_lo_que_ya_tenia(): void
    {
        $this->entrar(editaEpi: true);
        Paciente::create(['identificador_unico' => '1144000111', 'nombre' => 'PEREZ GOMEZ ANA',
                          'id_historia' => '9900033', 'asegurador' => 'EMSSANAR EPS SAS', 'sexo' => 'F']);

        $this->post(route('registro-manual.store'), $this->datosManual(['sexo' => '', 'fecha_nacimiento' => '']))
            ->assertSessionHasNoErrors();

        $this->assertSame(1, Paciente::count());
        $muestra = EpidemiologiaRegistro::firstOrFail();
        $this->assertSame('9900033', $muestra->id_historia);
        $this->assertSame('EMSSANAR EPS SAS', $muestra->asegurador);
        $this->assertSame('F', $muestra->sexo);
    }

    public function test_no_registra_dos_veces_la_misma_muestra(): void
    {
        $this->entrar(admin: true);
        $this->post(route('registro-manual.store'), $this->datosManual());

        $this->post(route('registro-manual.store'), $this->datosManual())
            ->assertSessionHasErrors('microorganismo', null, 'manual');
        $this->assertSame(1, EpidemiologiaRegistro::count());
    }

    public function test_el_servicio_debe_ser_del_catalogo(): void
    {
        $this->entrar(admin: true);
        $this->post(route('registro-manual.store'), $this->datosManual(['ubicacion' => 'Inventado']))
            ->assertSessionHasErrors('ubicacion', null, 'manual');
    }

    public function test_sin_permiso_de_epidemiologia_no_se_registra(): void
    {
        $this->entrar();
        $this->post(route('registro-manual.store'), $this->datosManual())->assertForbidden();
        $this->get(route('registro-manual.paciente', ['documento' => '1']))->assertForbidden();
    }

    public function test_la_busqueda_de_paciente_devuelve_sus_datos(): void
    {
        $this->entrar(admin: true);
        Paciente::create(['identificador_unico' => '99000222', 'nombre' => 'APELLIDO INVENTADO', 'tipo_identificacion' => 'CC',
                          'fecha_nacimiento' => '1950-01-01']);

        $this->getJson(route('registro-manual.paciente', ['documento' => '99.000.222']))
            ->assertOk()->assertJson(['existe' => true, 'nombre' => 'APELLIDO INVENTADO', 'fecha_nacimiento' => '1950-01-01']);
        $this->getJson(route('registro-manual.paciente', ['documento' => '999']))->assertJson(['existe' => false]);
    }

    // ── Microorganismo tóxico ───────────────────────────────────────────

    public function test_reconoce_el_toxico_dentro_del_nombre_del_laboratorio(): void
    {
        $this->assertNotNull(Microorganismo::avisoToxico('Clostridium difficile toxin A/B'));
        $this->assertNotNull(Microorganismo::avisoToxico("Clostridioides difficile\u{200B}"));
        $this->assertNotNull(Microorganismo::avisoToxico('CLOSTRIDIUM DIFFICILE'));
        $this->assertNull(Microorganismo::avisoToxico('TOXINA A CLOSTRIDIUM NEGATIVO. ANTIGENO CLOSTRIDIUM POSITIVO'));
        $this->assertNull(Microorganismo::avisoToxico('Escherichia coli'));
        $this->assertNull(Microorganismo::avisoToxico(null));
    }
}
