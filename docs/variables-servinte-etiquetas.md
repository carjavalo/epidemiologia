# Variables del Excel de Servinte ↔ etiqueta del campo en la página

Lista simple: columna del Excel crudo y la **etiqueta tal como se ve en pantalla**.

- Las etiquetas salen de `resources/views/registros/index.blade.php` (`<label>` y `<dt>`).
- **(ficha)** = etiqueta de la ficha del paciente, no es editable.
- **(editable)** = el equipo lo puede escribir en el formulario.
- **(sin campo)** = la columna existe en la base pero no hay nada en pantalla para verla.
- **—** = no hay nada equivalente en la página.

---

## Hoja `Grupo1` — paciente y atención (12 columnas)

| Columna del Excel | Etiqueta en la página |
|---|---|
| `id` | **Identificación** (ficha) |
| `historia` | **Historia clínica** (ficha) |
| `tid` | **Tipo ID** (editable) |
| `sexo` | **Sexo** (ficha) |
| `fecnacto` | **Nacimiento** (ficha) |
| `municipio` | **Municipio** (editable) |
| `nombre` *(es el municipio, no el paciente)* | **Municipio** / **Departamento** (editable) |
| `eapb` | **Asegurador** (editable) |
| `episodio` | — *(existe la columna `cod_episodio`, sin campo)* |
| `zona` | — |
| `tipo` *(1ª: tipo de atención)* | — |
| `tipo` *(2ª: pagador)* | — |

## Hoja `Grupo2` — servicio y estancia (11 columnas)

| Columna del Excel | Etiqueta en la página |
|---|---|
| `sernom` | **Servicio (Servinte)** (ficha) |
| `ningreso` | **Ubicación** (editable) |
| `episerfch` | **Fecha de ingreso** (editable) |
| `fecegreso` | **Egreso** (editable) |
| `episerfsa` | — |
| `segreso` | — |
| `episersec` | — |
| `episerser` | — |
| `epiinaubi` | — |
| `epiinaepi` | — *(llave)* |
| `pachis` | — *(repetido de Grupo1)* |

## Hoja `CIe10` — diagnósticos (10 columnas)

| Columna del Excel | Etiqueta en la página |
|---|---|
| `dxIngreso` | **Diagnóstico de ingreso** (editable) |
| `Cie10` | (sin campo) *columna `cie10`* |
| `Nombre` | (sin campo) *columna `diagnostico`* |
| `fecDX` | — **NO es «Fecha de Dx. de infección»**, esa la decide epidemiología |
| `DxPPAL` | — |
| `dxEgreso` | — |
| `Estado` | — |
| `secDx` | — |
| `Episodio` | — *(llave)* |
| `Historia` | — *(repetido)* |

## Hoja `MedicaInsumos` — medicamentos (15 columnas)

| Columna del Excel | Etiqueta en la página |
|---|---|
| `Dosis` | **DOSIS SUMINISTRADA** (editable) |
| `Frecuencia` | **FRECUENCIA** (editable) |
| `vianom` | **VÍA DE ADMINISTRACIÓN** (editable) |
| `Duracion` | **TIEMPO DE TRATAMIENTO** (editable) — *ver aviso 2* |
| `Fecha` | (sin campo) *columnas `fecha_suministro`, `fecha_inicio_antibiotico`* |
| `actnom` *(nombre del medicamento)* | (sin campo) *columna `antimicrobiano`* — **ver aviso 1** |
| `uninom` | (sin campo) *columna `presentacion`* |
| `Sala` | (sin campo) *columna `nom_sala`* |
| `Medicamento` | — *(código interno)* |
| `Unidad` | — *(código de `uninom`)* |
| `Via` | — *(código de `vianom`; `NA` = NASAL)* |
| `secuencia` | — |
| `Urgente` | — |
| `Episodio` | — *(llave)* |
| `Historia` | — *(repetido)* |

---

## Dos avisos que salieron al armar esta lista

### 1. En la página no hay ningún campo para escribir CUÁL antibiótico

Reviso los dos campos que parecían serlo:

| Etiqueta | Campo | Catálogo | Qué contiene |
|---|---|---|---|
| **PERFIL** | `id_pantimicrobiano` | `pantimicrobiano` — 3 filas | Anti/bacteriano, Anti/micótico, Anti/Viral |
| **PERFIL ANTIMICROBIANO** | `id_perfil_antimicrobiano` | `perfiles` — **0 filas** | catálogo vacío |

Ninguno es el medicamento. «PERFIL» solo guarda el **tipo** (bacteriano / micótico / viral),
y «PERFIL ANTIMICROBIANO» apunta a un catálogo vacío, así que ese select sale sin opciones.

El nombre del antibiótico vive en la columna `antimicrobiano`, que **nunca se digitó**: la
llenaba la importación del Excel de PROA.

Esto encaja con lo que usted dijo —que la base de PROA ya no hace falta porque Servinte tiene
esos datos—: **`actnom` de `MedicaInsumos` es exactamente lo que reemplaza esa columna.**
Son 66.991 órdenes con el nombre comercial del medicamento ya cargadas.

### 2. `Duracion` no es el tiempo de tratamiento

El valor que domina es `24HORAS`, que es la **vigencia de la orden médica** (se renueva cada
día), no los días de antibiótico. Si se mapea directo a **TIEMPO DE TRATAMIENTO** los
indicadores de PROA quedan mal. Los días reales se cuentan como días distintos con orden del
mismo principio activo.

---

El detalle técnico (tipos de dato, cobertura de cada hoja, campos calculados y lo que el
extracto no trae) está en [variables-servinte.md](variables-servinte.md).
