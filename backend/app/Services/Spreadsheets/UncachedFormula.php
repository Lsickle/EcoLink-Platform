<?php

namespace App\Services\Spreadsheets;

/**
 * Spec 020 (research R7, Clarification 18): marcador de `SafeXlsxReader::read()`
 * con `cachedFormulaValues` para una celda con fórmula que no trae el valor
 * que guardó la hoja de cálculo. El servidor nunca calcula fórmulas, así que
 * esa celda no tiene valor: el llamador la reporta como error
 * (`FORMULA_WITHOUT_VALUE`).
 */
final class UncachedFormula {}
