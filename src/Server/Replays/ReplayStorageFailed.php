<?php

declare(strict_types=1);

namespace Phattarachai\WatchtowerLaravel\Server\Replays;

use RuntimeException;

/**
 * @internal thrown inside the segment transaction so the rows roll back with a failed disk write
 */
final class ReplayStorageFailed extends RuntimeException {}
