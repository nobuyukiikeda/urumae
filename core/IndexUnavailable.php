<?php
declare(strict_types=1);

namespace MF;

/** 本番で index.json が無い・読めない（fail closed で記事を出さない） */
final class IndexUnavailable extends \RuntimeException
{
}
