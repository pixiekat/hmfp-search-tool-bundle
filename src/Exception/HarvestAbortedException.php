<?php
declare(strict_types=1);
namespace Pixiekat\HMFPSearchToolBundle\Exception;

/**
 * Thrown by an interest source when the WHOLE run must stop, not just one
 * physician: an API key that is wrong, credit that has run out, access that
 * has been revoked. Every remaining physician would fail the same way.
 *
 * hmfp:interests:harvest catches this specifically so it can still flush the
 * batch in progress before stopping. That matters for paid sources: the
 * physicians already answered in this batch cost money, and an uncaught
 * exception would roll their edits back and waste it.
 *
 * Any other exception from a source is either handled by the source itself
 * (skip one physician) or a genuine crash.
 */
final class HarvestAbortedException extends \RuntimeException {
}
