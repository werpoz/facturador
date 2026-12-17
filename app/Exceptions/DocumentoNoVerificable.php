<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * El proveedor dice que ese número ya existe, pero no se puede comprobar que sea este comprobante.
 * Reintentar no lo arregla: hace falta que una persona lo revise.
 */
class DocumentoNoVerificable extends RuntimeException {}
