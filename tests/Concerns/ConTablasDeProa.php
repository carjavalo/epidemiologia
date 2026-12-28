<?php

namespace Tests\Concerns;

/** Las tablas de PROA y de pacientes, para pruebas que arman a mano las demás. */
trait ConTablasDeProa
{
    protected function crearTablasDeProa(): void
    {
        $this->artisan('migrate', ['--path' => array_map(fn ($m) => "database/migrations/{$m}.php", [
            '2025_06_05_213518_create_procedimientos_table',
            '2025_06_06_190439_rename_procedimientos_to_deta_procedimientos',
            '2025_06_09_123310_create_encabezados_procedimientos_table',
            '2025_06_09_123455_update_encabezados_procedimientos_structure',
            '2025_06_09_123536_drop_and_create_encabezados_procedimientos',
            '2025_06_09_125252_add_id_procedi_to_deta_procedimientos',
            '2026_04_27_000001_create_intervenciones_proa_table',
            '2026_05_27_000002_create_pacientes_table',
            '2026_10_22_000006_marcar_antimicrobianos_en_procedimientos',
            '2026_11_30_000001_add_complementarios_servinte_to_pacientes',
            '2026_12_23_000002_unir_proa_con_pacientes',
        ])])->assertSuccessful();
    }
}
