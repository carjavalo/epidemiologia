# Variables que se extraen del Excel crudo de SERVINTE

Equivalencia campo por campo: **columna del Excel → columna en la base → campo del formulario de epidemiología**.

Generado desde el código, no de memoria. Las fuentes de verdad son:

- `app/Console/Commands/ImportarServintec.php` → constante `HOJAS` (el mapeo de columnas)
- `app/Support/ConsolidadoServintec.php` → cómo se derivan los campos calculados
- `app/Http/Controllers/RegistrosController.php` → lo que la página lee hoy
- `app/Http/Controllers/SeguimientoMicrobiologicoController.php` → constantes `POSICIONES_EPI` y `MAPA_EPI` (el Excel de Epicenter)

Extracto medido: `datos1001-1016.xlsx`, 1 al 16 de octubre de 2026, 120.748 filas en 4 hojas.

## Antes de leer las tablas: el formulario tiene dos tipos de campo

Esto importa porque cambia qué significa «campo del formulario» en cada fila.

**1. Campos editables de epidemiología** — se guardan en lote, un registro por muestra.
Se llaman `registros[<id>][campo]`. Son **12**, y son los únicos de la sección de
microbiología que el equipo puede escribir desde la página:

```
ubicacion  tipo_muestra  sede  n_reporte  fecha_toma_muestra  fecha_reporte
microorganismo  cultivo_num  sensibles  intermedios  resistentes
marcadores_resistencia
```

**2. Campos editables de PROA y de la sección quirúrgica** — se llaman `campo` a secas.
Son **71**: `asegurador`, `peso`, `egreso`, `diagnostico_ingreso`, `via_aplicacion`,
`dosis_suministrada`, `id_pantimicrobiano`, `id_frecuencia`, `tiempo_tratamiento`,
`fecha_ingreso_hosp`, `tipo_id`, `municipio`, `departamento`… y el resto de la
intervención PROA.

**3. Columnas que existen en la base pero NO tienen campo en el formulario.** Son 115
columnas en `seguimiento_microbiologico` contra 83 campos editables: la diferencia solo
la puede llenar una importación. Entre ellas: `id_historia`, `codigo_lis`,
`identificador_unico`, `sexo`, `fecha_nacimiento`, `cod_episodio`, `nom_sala`,
`num_cama`, `cie10`, `cod_diag`, `diagnostico`, `antimicrobiano`, `cantidad`,
`presentacion`, `frecuencia_suministro`, `fecha_suministro`, `fecha_inicio_antibiotico`,
`dias_antibiotico`, `fecha_ingreso`, `egreso_fuente`.

En las tablas de abajo marco **[form]** cuando es un campo editable y **[col]** cuando es
solo una columna de la base. Casi todo lo que aporta Servinte cae en **[col]**, y tiene
sentido: son datos del hospital, no cosas que el equipo deba digitar.

---

## Lo primero: cuánto de esto se está usando

De las 48 columnas que se extraen, **la página hoy consume 2**.

| Tabla | ¿Quién la consume? |
|---|---|
| `servintec_grupo1` | solo el consolidador |
| `servintec_grupo2` | solo el consolidador |
| `servintec_cie10` | **nadie todavía** |
| `servintec_medicamentos` | **nadie todavía** |
| `servintec_episodios` | la página (cabecera), el resolvedor, los comandos |
| `servintec_resoluciones` | el resolvedor y los comandos |

Lo que la página lee de verdad, hoy:

| Dato | De dónde sale | Dónde se ve |
|---|---|---|
| Historia clínica | `servintec_grupo1.historia` | cabecera y ficha del paciente |
| Servicio | `servintec_grupo2.sernom` → `servintec_episodios.servicio_actual` | ficha del paciente |

Todo lo demás está **cargado y listo**, pero ninguna pantalla lo pide aún. Por eso la
columna «estado» de las tablas de abajo importa tanto como la equivalencia.

Significado de los estados:

- **EN USO** — la página ya lo muestra.
- **LISTO** — está en la base, bien tipado; falta decidir dónde ponerlo.
- **PROPUESTA** — la equivalencia con el formulario es mi sugerencia, no una decisión tomada. Hay que validarla.
- **SIN USO** — se extrae pero no se le ve utilidad clara; se puede dejar de extraer.

---

## Hoja `Grupo1` — identidad del paciente y la atención

21.935 filas, una por atención. Es la tabla maestra: de aquí salen la historia clínica y el documento.

| Columna del Excel | Columna en `servintec_grupo1` | Tipo | Campo del formulario | Estado |
|---|---|---|---|---|
| `id` | `numero_documento` + `documento_norm` | texto | **[col]** `pacientes.identificador_unico` — **la llave del cruce** | EN USO |
| `historia` | `historia` | texto | **[col]** `pacientes.id_historia` → ficha «Historia clínica» | EN USO |
| `episodio` | `episodio` | texto | **[col]** `cod_episodio` (existe, hoy vacía) | PROPUESTA |
| `tid` | `tipo_documento` | texto | **[form]** `tipo_id` — el único campo de identidad editable | PROPUESTA |
| `sexo` | `sexo` | texto | **[col]** `pacientes.sexo` — hoy lo llena Epicenter | PROPUESTA |
| `fecnacto` | `fecha_nacimiento` | fecha | **[col]** `pacientes.fecha_nacimiento` — hoy lo llena Epicenter | PROPUESTA |
| `municipio` | `municipio_cod` | texto | **[form]** `municipio` | PROPUESTA |
| `nombre` | `municipio_nombre` | texto | **[form]** `municipio` / `departamento`. **Ojo: es el nombre del MUNICIPIO, no del paciente** | PROPUESTA |
| `eapb` | `eapb` | texto | **[form]** `asegurador` | PROPUESTA |
| `zona` | `zona` | texto | sin equivalente (urbano/rural) | SIN USO |
| `tipo` | `tipo_episodio` | texto | sin equivalente. Valores: CEXT, URGE, HOSP, HISC, EEXT | LISTO |
| `tipo` (2ª vez) | `tipo_pagador` | texto | sin equivalente (régimen) | SIN USO |

> El Excel trae **dos columnas llamadas `Tipo`**. El importador las distingue por posición: la primera es el tipo de atención, la última el pagador.

---

## Hoja `Grupo2` — movimientos por servicio

5.299 filas. Una por estancia en un servicio. **Solo cubre 3.811 de las 21.935 atenciones (17 %).**

| Columna del Excel | Columna en `servintec_grupo2` | Tipo | Campo del formulario | Estado |
|---|---|---|---|---|
| `sernom` | `servicio_nombre` → `episodios.servicio_actual` | texto | **[col]** ficha «Servicio (Servinte)», campo propio | EN USO |
| `epiinaepi` | `episodio` | texto | llave con Grupo1 | EN USO |
| `episerfch` | `fecha_entrada` | fecha-hora | **[form]** `fecha_ingreso_hosp` · **[col]** `fecha_ingreso` | PROPUESTA |
| `fecegreso` | `fecha_egreso_episodio` | fecha | **[form]** `egreso` · **[col]** `egreso_fuente` | PROPUESTA |
| `ningreso` | `servicio_ingreso_episodio` | texto | **[form]** `ubicacion` (el select de servicios). **Cuidado: ese campo lo edita el equipo; ver la advertencia abajo** | PROPUESTA |
| `episerfsa` | `fecha_salida` | fecha-hora | se usa para calcular, no se muestra | LISTO |
| `segreso` | `servicio_egreso_episodio` | texto | sin equivalente | LISTO |
| `episersec` | `secuencia` | entero | ordena la ruta del paciente | LISTO |
| `episerser` | `servicio_cod` | texto | código interno; el nombre es lo útil | LISTO |
| `epiinaubi` | `ubicacion_actual_cod` | texto | 13 códigos sin nombre en el catálogo | SIN USO |
| `pachis` | `historia` | texto | redundante con Grupo1 (0 discrepancias) | SIN USO |

**No viene en esta hoja:** la cama. El extracto solo trae servicio. La columna `num_cama`
existe en la base pero no tiene campo en el formulario, así que hoy nadie la puede llenar:
ni el equipo ni la importación. Hay que solicitarla a Gestión de la Información.

> ### Advertencia sobre `ubicacion`
>
> `ubicacion` es el **único** campo donde Servinte y el equipo se pisarían. Es un campo
> editable (el select de servicios) y a la vez el servicio lo sabe Servinte.
>
> Por eso en la ficha el servicio de Servinte se muestra en un campo **aparte**
> («Servicio (Servinte)») y no sobreescribe `ubicacion`. Si algún día se decide que
> Servinte manda, hay que decidir antes qué pasa con las correcciones que el equipo ya
> hizo a mano — son 1.043 registros de ubicación que se estandarizaron en octubre.
>
> Además los vocabularios no coinciden todavía: de los 59 nombres de servicio de
> Servinte, 11 coinciden con el catálogo de la página, 26 por equivalencia y **22 con
> nada** (`UCI 2 HUV`, `QUIROFANO CARTAGO`, `HORIZONTE HOSPITALIZACIÓN 1`…).

---

## Hoja `CIe10` — diagnósticos

26.524 filas. Cubre 15.778 atenciones (72 %) — mucho mejor que los movimientos.

| Columna del Excel | Columna en `servintec_cie10` | Tipo | Campo del formulario | Estado |
|---|---|---|---|---|
| `Cie10` | `cie10` | texto | **[col]** `cie10` + `cod_diag` | PROPUESTA |
| `Nombre` | `nombre` | texto | **[col]** `diagnostico` | PROPUESTA |
| `dxIngreso` | `dx_ingreso` | sí/no | **[form]** `diagnostico_ingreso` | PROPUESTA |
| `DxPPAL` | `dx_principal` | sí/no | elige cuál de los diagnósticos mostrar | PROPUESTA |
| `fecDX` | `fecha_dx` | fecha-hora | **NO es `fecha_dx_infeccion`**: esa la determina epidemiología | LISTO |
| `dxEgreso` | `dx_egreso` | sí/no | sin equivalente | LISTO |
| `Estado` | `estado` | texto | C / E / R / D | LISTO |
| `secDx` | `sec_dx` | entero | llave de la fila | LISTO |
| `Episodio` | `episodio` | texto | llave con Grupo1 | LISTO |
| `Historia` | `historia` | texto | redundante | SIN USO |

> Cuidado con `fecDX`: es la fecha en que se registró el diagnóstico en Servinte, **no** la
> fecha de diagnóstico de la infección, que es un juicio del equipo de epidemiología.
> Confundirlas falsearía los indicadores.

---

## Hoja `MedicaInsumos` — medicamentos e insumos

66.991 filas. Cubre 1.907 atenciones. 1.520 ítems distintos, de los cuales hay que separar
los antimicrobianos del resto (gasas, jeringas, soluciones).

| Columna del Excel | Columna en `servintec_medicamentos` | Tipo | Campo del formulario (sección PROA) | Estado |
|---|---|---|---|---|
| `actnom` | `nombre_item` | texto | **[form]** `id_pantimicrobiano` · **[col]** `antimicrobiano` | PROPUESTA |
| `Dosis` | `dosis` | texto | **[form]** `dosis_suministrada` · **[col]** `cantidad` | PROPUESTA |
| `Frecuencia` | `frecuencia` | texto | **[form]** `id_frecuencia` · **[col]** `frecuencia_suministro` | PROPUESTA |
| `vianom` | `via` | texto | **[form]** `via_aplicacion` | PROPUESTA |
| `Fecha` | `fecha_orden` | fecha | **[col]** `fecha_suministro`, `fecha_inicio_antibiotico` | PROPUESTA |
| `uninom` | `unidad` | texto | **[col]** `presentacion` | PROPUESTA |
| `Duracion` | `duracion` | texto | **[form]** `tiempo_tratamiento` · **[col]** `dias_antibiotico`. **Leer el aviso 1** | PROPUESTA |
| `Sala` | `sala` | texto | **[col]** `nom_sala` | PROPUESTA |
| `Medicamento` | `codigo_item` | texto | llave para clasificar antimicrobianos | LISTO |
| `Unidad` | `unidad_cod` | texto | código de `uninom` | LISTO |
| `Via` | `via_cod` | texto | código de `vianom`. **`NA` = NASAL**, no «no aplica» | LISTO |
| `secuencia` | `secuencia_servicio` | entero | cruza con Grupo2 solo el 55 % | SIN USO |
| `Urgente` | `urgente` | texto | N / U / E (E sin significado conocido) | SIN USO |
| `Episodio` | `episodio` | texto | llave con Grupo1 | LISTO |
| `Historia` | `historia` | texto | redundante | SIN USO |

Hay dos avisos importantes en esta hoja:

1. **`Duracion` no es la duración del tratamiento.** El valor dominante es `24HORAS`, que es la
   vigencia de la orden médica (se renueva cada día), no los días de antibiótico. Para los días
   reales hay que contar días distintos con orden del mismo principio activo.
2. **`Fecha` no trae hora.** Todas vienen a las 00:00. No hay fecha de suspensión ni de
   administración, solo de orden.

---

## Campos calculados: `servintec_episodios`

No vienen del Excel. Los deduce `ConsolidadoServintec` porque **Grupo1 no trae fecha de ingreso**.

| Columna | Cómo se calcula | Estado |
|---|---|---|
| `fecha_desde` / `fecha_hasta` | la primera y última fecha vista en CUALQUIER hoja | EN USO |
| `servicio_actual` | el movimiento sin fecha de salida; si no hay, el de mayor secuencia | EN USO |
| `abierto_al_corte` | hay un movimiento sin salida → seguía internado al 16/10/2026 | EN USO |
| `origen_fechas` | de qué hoja salió la ventana: movimientos / diagnósticos / medicamentos / mixto | LISTO |
| `tiene_movimiento` | Grupo2 cubre el episodio (solo 17 %) | EN USO |
| `egresado`, `fecha_egreso` | de `fecegreso` | LISTO |
| `n_movimientos`, `n_diagnosticos`, `n_ordenes` | conteos | LISTO |

Sin esto, el 83 % de las atenciones no se podría ubicar en el tiempo: los movimientos cubren
3.811 episodios, pero sumando diagnósticos y medicamentos se llega a 17.658.

---

## Lo que el formulario pide y el extracto NO trae

| Campo | Situación |
|---|---|
| `num_cama` **[col]** | Grupo2 solo trae servicio. Hay que solicitarlo. Hoy nadie puede llenarlo: no tiene campo en el formulario ni fuente |
| `peso` **[form]** | no viene en ninguna hoja. Lo sigue digitando el equipo |
| `egreso` **[form]** (estado y destino) | solo viene la FECHA de egreso, no el estado ni el destino |
| `nombre` del paciente **[col]** | **no viene.** La columna `Nombre` de Grupo1 es el municipio. El nombre sigue saliendo de Epicenter |
| microorganismos, cultivos, sensibilidad | Servinte no tiene microbiología. Eso es Epicenter, y así se queda |
| dispositivos invasivos con fechas | no viene |
| aislamientos | no viene |
| triage, signos vitales, escalas | no viene |
| herida, ASA, profilaxis quirúrgica | no viene (la hoja `CX`, que no importamos, trae parte) |

---

## Hojas que existen y NO se importan

| Hoja | Filas | Por qué quedó fuera |
|---|---|---|
| `CX` | procedimientos quirúrgicos | se acordó dejarla para después; tiene datos útiles para la sección quirúrgica |
| `Facturacion` | solo 161 episodios | cobertura demasiado baja para ser útil |

---

## Resumen para decidir

De las **48 columnas** que se extraen:

| | cuántas | qué significa |
|---|---|---|
| EN USO | 2 | historia clínica y servicio. Es todo lo que la página muestra hoy |
| PROPUESTA | 22 | la equivalencia la sugiero yo; hay que validarla con epidemiología |
| LISTO | 16 | cargadas y bien tipadas, sin destino decidido |
| SIN USO | 8 | se pueden dejar de extraer sin perder nada |

De las 22 propuestas, **6 irían a un campo editable** del formulario (`tipo_id`,
`municipio`, `asegurador`, `fecha_ingreso_hosp`, `egreso`, `diagnostico_ingreso`,
`via_aplicacion`, `dosis_suministrada`, `id_frecuencia`, `id_pantimicrobiano`,
`tiempo_tratamiento`) y el resto a columnas que hoy solo puede llenar una importación.

**Esa es la decisión de fondo que falta tomar:** cuando Servinte trae un dato que el equipo
también puede escribir, ¿quién manda? Mi recomendación es la misma regla que ya aplicamos con
la historia clínica: Servinte **propone**, la página **muestra la propuesta**, y el dato no se
escribe encima de lo que digitó el equipo sin que alguien lo apruebe. Eso ya está implementado
y probado para la historia clínica; extenderlo a los demás campos es repetir el patrón.

**9 campos** no los puede llenar el extracto: hay que pedirlos a Gestión de la Información o
aceptar que los siga digitando el equipo.

Lo que **no** depende de ninguna decisión: nada de esto se ve hasta que llegue un extracto que
cubra el periodo de las muestras (julio 2025 – julio 2026). El actual es de 16 días de octubre
de 2026 y no se solapa con ninguna muestra.
