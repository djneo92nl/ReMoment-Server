<?php

namespace App\Domain\DlnaServer;

/** A SearchCriteria the server cannot read (SOAP error 708). */
final class SearchSyntax extends \InvalidArgumentException {}
