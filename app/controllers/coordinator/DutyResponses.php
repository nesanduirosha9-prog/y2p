<?php

namespace app\controllers\coordinator;

use app\core\Clock;
use app\core\Response;
use app\models\DutyModel;
use app\models\TermModel;
use app\services\DutyBoardState;
use app\services\DutyAllocator;
use PDO;

// DutyResponses: what the two duty controllers (DutyBoardController and
// DutyDecisionsController) both do after deciding: save the people picked,
// answer with the duties as they are now, and the "nothing was saved" 500.
// A trait: PHP copies these methods into each class that `use`s it.
// (Part of DutiesController until 2026-11-29.)
trait DutyResponses
{
    /** Saves each picked person onto the duty and into the allocator's copy. */
    protected function addPicks(PDO $pdo, DutyAllocator $alloc, string $dutyId, array $picked, string $how, string $note): void
    {
        $model = new DutyModel();
        foreach ($picked as $code) {
            $model->addAssignment($pdo, $alloc->duty($dutyId), $code, $how, $note, $_SESSION['staff_code']);
            $alloc->apply($dutyId, $code);
        }
    }

    /**
     * The answer to every successful action: the duties it touched, fresh
     * from the database, plus $extra. Empty lists are left out.
     */
    protected function respond(Response $response, array $dutyIds, array $extra): void
    {
        $model  = new DutyModel();
        $duties = [];
        foreach ($dutyIds as $id) {
            $duty = $model->find($id);
            if ($duty !== null) {
                $duties[] = $duty;
            }
        }

        // + the board's rule-driven state after the change (problems,
        // covers, request checks: DutyBoardState), because one change can
        // alter another duty's or request's (someone is now booked).
        $out = ['success' => true, 'duties' => $duties, 'state' => self::boardState()];
        foreach ($extra as $key => $list) {
            if ($list !== []) {
                $out[$key] = $list;
            }
        }
        $response->json($out);
    }

    /**
     * DutyBoardState::forBoard() for the current term: what the page draws
     * from the rules. Every answer of the two duty controllers carries it.
     */
    protected static function boardState(): ?array
    {
        // Worked out AFTER the change was committed and the people were
        // told: if this fails, the change still stands, so the answer must
        // still say so. The page then keeps its last state and asks for a
        // reload (scheduler.js applyServer()); the error goes to the PHP log.
        try {
            return DutyBoardState::forBoard(TermModel::current()['term_end'] ?? Clock::today());
        } catch (\Throwable $e) {
            error_log('DutyBoardState after a saved change: ' . $e->getMessage());
            return null;
        }
    }

    protected function saveFailed(Response $response): void
    {
        $response->json(['success' => false, 'message' => 'Could not save. Nothing was changed.'], 500);
    }
}
