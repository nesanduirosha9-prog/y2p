<?php

namespace app\controllers;

use app\core\Database;
use app\core\Response;
use app\models\TermModel;

// WorkloadGuards: the small checks every Part 1 JSON controller starts with,
// written once. A trait is a set of methods PHP copies into each class that
// says `use WorkloadGuards;`, so they behave exactly as if each class had its
// own copy (they were private copies until 2026-11-29; now protected).
//   currentTerm()  the term every write works in; 409 when none is published
//   lock()         one writer at a time, with the class's LOCK_NAME / LOCK_BUSY
//   text()         a trimmed string from the JSON body
// Used by coordinator\AllocationsController, coordinator\DutyBoardController,
// coordinator\DutyDecisionsController and instructor\DutyRequestsController.
trait WorkloadGuards
{
    /**
     * The term every write here acts on: the current one. With no published
     * term this answers 409 (TermModel::assertWritable()'s message) and
     * returns null, and the endpoint stops.
     */
    protected function currentTerm(Response $response): ?array
    {
        $term = TermModel::current();
        try {
            TermModel::assertWritable($term);
        } catch (\DomainException $e) {
            $response->json(['success' => false, 'message' => $e->getMessage()], 409);
            return null;
        }
        return $term;
    }

    /**
     * One writer at a time: a MySQL named lock (decision D7). The class says
     * which lock and what to answer when it is busy:
     *   private const LOCK_NAME = 'staffsync_duties';
     *   private const LOCK_BUSY = 'Someone else is allocating right now. Try again.';
     * Only a class that calls lock() defines them (the matrix and the two
     * duty controllers; instructor\DutyRequestsController never locks).
     * Waits up to 5 seconds, then answers 409 (json() ends the request).
     * MariaDB releases the lock when the request ends and PHP closes the
     * connection, so no RELEASE_LOCK is needed.
     */
    protected function lock(Response $response): void
    {
        $got = Database::getConnection()->query("SELECT GET_LOCK('" . self::LOCK_NAME . "', 5)")->fetchColumn();
        if ((int) $got !== 1) {
            $response->json(['success' => false, 'message' => self::LOCK_BUSY], 409);
        }
    }

    /**
     * A body value as a trimmed string, or '' when it is missing or not a
     * string (an array or number sent where text was expected), so the checks
     * below always compare plain strings.
     */
    protected function text(array $body, string $key): string
    {
        return is_string($body[$key] ?? null) ? trim($body[$key]) : '';
    }
}
