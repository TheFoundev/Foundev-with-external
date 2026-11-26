
<?php


/**
 * FOUNDEV — STUDENT TEAM API
 *
 * File:
 * institute-users/api/student/team.php
 *
 * GET:
 *   Load team, members, invitations and join requests.
 *
 * POST actions:
 *   create_team
 *   search_student
 *   invite_student
 *   respond_invitation
 *   request_to_join
 *   respond_join_request
 *   cancel_join_request
 *   leave_team
 *   remove_member
 */

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');
header('X-Content-Type-Options: nosniff');

/* =========================================================
   1. RESPONSE HELPERS
========================================================= */

function teamJson(int $status, array $data): never
{
    http_response_code($status);

    echo json_encode(
        $data,
        JSON_UNESCAPED_UNICODE |
        JSON_UNESCAPED_SLASHES |
        JSON_INVALID_UTF8_SUBSTITUTE
    );

    exit;
}

function teamError(int $status, string $message): never
{
    teamJson($status, [
        'success' => false,
        'message' => $message
    ]);
}

/* =========================================================
   2. SESSION
========================================================= */


if (session_status() === PHP_SESSION_ACTIVE) {
    session_write_close();
}

if (session_status() !== PHP_SESSION_ACTIVE) {
    session_name('foundev_student_sid');
    session_start();
}


$studentId = filter_var(
    $_SESSION['student_id'] ?? null,
    FILTER_VALIDATE_INT
);

if (!$studentId || $studentId <= 0) {
    teamError(401, 'Student session expired. Please sign in again.');
}

/* =========================================================
   3. DATABASE CONNECTION
========================================================= */

$pdo = null;
$directory = __DIR__;
$dbConfigFound = false;

for ($i = 0; $i < 10; $i++) {
    $candidate = $directory . '/backend/config/db.php';

    if (is_file($candidate)) {
        require_once $candidate;
        $dbConfigFound = true;
        break;
    }

    $parent = dirname($directory);

    if ($parent === $directory) {
        break;
    }

    $directory = $parent;
}

if (!$dbConfigFound || !($pdo instanceof PDO)) {
    teamError(500, 'Database configuration could not be loaded.');
}

$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);

/* =========================================================
   4. VERIFY STUDENT
========================================================= */

try {
    $stmt = $pdo->prepare("
        SELECT
            id,
            institution_id,
            username,
            full_name,
            account_status
        FROM institute_students
        WHERE id = :student_id
        LIMIT 1
    ");

    $stmt->execute([
        'student_id' => $studentId
    ]);

    $student = $stmt->fetch();

    if (
        !$student ||
        strtolower((string) $student['account_status']) !== 'active'
    ) {
        teamError(403, 'Your student account is unavailable.');
    }

    $institutionId = (int) $student['institution_id'];

    if ($institutionId <= 0) {
        teamError(403, 'Your account is not linked to an institution.');
    }

} catch (Throwable $e) {
    error_log('[Foundev Team] Student verification: ' . $e->getMessage());
    teamError(500, 'Unable to verify student account.');
}

/* =========================================================
   5. INPUT HELPERS
========================================================= */

function teamReadInput(): array
{
    $contentType = $_SERVER['CONTENT_TYPE'] ?? '';

    if (stripos($contentType, 'application/json') === false) {
        teamError(415, 'Send requests using application/json.');
    }

    try {
        $data = json_decode(
            file_get_contents('php://input') ?: '',
            true,
            512,
            JSON_THROW_ON_ERROR
        );
    } catch (JsonException $e) {
        teamError(400, 'Invalid JSON request.');
    }

    if (!is_array($data)) {
        teamError(400, 'Invalid request data.');
    }

    return $data;
}

function teamString(mixed $value, int $maxLength = 100): string
{
    if (!is_string($value)) {
        return '';
    }

    return trim(substr($value, 0, $maxLength));
}

function teamId(mixed $value): int
{
    $id = filter_var($value, FILTER_VALIDATE_INT);

    return ($id && $id > 0) ? (int) $id : 0;
}

function teamRequireMembership(PDO $pdo, int $studentId): array
{
    $stmt = $pdo->prepare("
        SELECT
            tm.id AS membership_id,
            tm.team_id,
            tm.member_role,
            t.team_name,
            t.institution_id,
            t.leader_student_id,
            t.team_status
        FROM student_team_members tm
        INNER JOIN student_teams t
            ON t.id = tm.team_id
        WHERE tm.student_id = :student_id
          AND tm.membership_status = 'active'
          AND t.team_status = 'active'
        LIMIT 1
    ");

    $stmt->execute([
        'student_id' => $studentId
    ]);

    $membership = $stmt->fetch();

    if (!$membership) {
        teamError(403, 'You are not part of an active team.');
    }

    return $membership;
}

function teamGetMembership(PDO $pdo, int $studentId): ?array
{
    $stmt = $pdo->prepare("
        SELECT
            tm.id AS membership_id,
            tm.team_id,
            tm.member_role,
            t.team_name,
            t.institution_id,
            t.leader_student_id,
            t.team_status
        FROM student_team_members tm
        INNER JOIN student_teams t
            ON t.id = tm.team_id
        WHERE tm.student_id = :student_id
          AND tm.membership_status = 'active'
          AND t.team_status = 'active'
        LIMIT 1
    ");

    $stmt->execute([
        'student_id' => $studentId
    ]);

    return $stmt->fetch() ?: null;
}

function teamRequireLeader(array $membership, int $studentId): void
{
    if ((int) $membership['leader_student_id'] !== $studentId) {
        teamError(403, 'Only the Team Leader can perform this action.');
    }
}

function teamCountMembers(PDO $pdo, int $teamId): int
{
    $stmt = $pdo->prepare("
        SELECT COUNT(*)
        FROM student_team_members
        WHERE team_id = :team_id
          AND membership_status = 'active'
    ");

    $stmt->execute([
        'team_id' => $teamId
    ]);

    return (int) $stmt->fetchColumn();
}

function teamGetDetails(PDO $pdo, int $teamId): array
{
    $stmt = $pdo->prepare("
        SELECT
            t.id,
            t.team_name,
            t.institution_id,
            t.leader_student_id,
            t.team_status,
            t.created_at,
            (
                SELECT COUNT(*)
                FROM student_team_members tm
                WHERE tm.team_id = t.id
                  AND tm.membership_status = 'active'
            ) AS member_count
        FROM student_teams t
        WHERE t.id = :team_id
        LIMIT 1
    ");

    $stmt->execute([
        'team_id' => $teamId
    ]);

    return $stmt->fetch() ?: [];
}

/* =========================================================
   6. REQUEST METHOD
========================================================= */

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

if (!in_array($method, ['GET', 'POST'], true)) {
    header('Allow: GET, POST');
    teamError(405, 'Method not allowed.');
}

/* =========================================================
   7. GET TEAM INFORMATION
========================================================= */

if ($method === 'GET') {
    try {
        $membership = teamGetMembership($pdo, (int) $studentId);

        $team = null;
        $members = [];
        $incomingJoinRequests = [];

        if ($membership) {
            $teamId = (int) $membership['team_id'];

            $team = teamGetDetails($pdo, $teamId);

            $stmt = $pdo->prepare("
                SELECT
                    s.id,
                    s.username,
                    s.full_name,
                    tm.member_role,
                    tm.joined_at
                FROM student_team_members tm
                INNER JOIN institute_students s
                    ON s.id = tm.student_id
                WHERE tm.team_id = :team_id
                  AND tm.membership_status = 'active'
                ORDER BY
                    CASE WHEN tm.member_role = 'leader' THEN 0 ELSE 1 END,
                    tm.joined_at ASC
            ");

            $stmt->execute([
                'team_id' => $teamId
            ]);

            $members = $stmt->fetchAll();

            if ((int) $membership['leader_student_id'] === (int) $studentId) {
                $stmt = $pdo->prepare("
                    SELECT
                        r.id,
                        r.student_id,
                        r.created_at,
                        s.username,
                        s.full_name
                    FROM student_team_join_requests r
                    INNER JOIN institute_students s
                        ON s.id = r.student_id
                    WHERE r.team_id = :team_id
                      AND r.request_status = 'pending'
                    ORDER BY r.created_at DESC
                ");

                $stmt->execute([
                    'team_id' => $teamId
                ]);

                $incomingJoinRequests = $stmt->fetchAll();
            }
        }

        // Invitations received by this student.

        $stmt = $pdo->prepare("
            SELECT
                i.id,
                i.team_id,
                i.created_at,
                t.team_name,
                s.username AS inviter_username,
                s.full_name AS inviter_name
            FROM student_team_invitations i
            INNER JOIN student_teams t
                ON t.id = i.team_id
            INNER JOIN institute_students s
                ON s.id = i.inviter_student_id
            WHERE i.invitee_student_id = :student_id
              AND i.invitation_status = 'pending'
              AND t.team_status = 'active'
              AND (
                  i.expires_at IS NULL
                  OR i.expires_at > NOW()
              )
            ORDER BY i.created_at DESC
        ");

        $stmt->execute([
            'student_id' => $studentId
        ]);

        $incomingInvitations = $stmt->fetchAll();

        // Invitations sent by this student.

        $stmt = $pdo->prepare("
            SELECT
                i.id,
                i.team_id,
                i.created_at,
                t.team_name,
                s.username AS invitee_username,
                s.full_name AS invitee_name
            FROM student_team_invitations i
            INNER JOIN student_teams t
                ON t.id = i.team_id
            INNER JOIN institute_students s
                ON s.id = i.invitee_student_id
            WHERE i.inviter_student_id = :student_id
              AND i.invitation_status = 'pending'
              AND t.team_status = 'active'
            ORDER BY i.created_at DESC
        ");

        $stmt->execute([
            'student_id' => $studentId
        ]);

        $outgoingInvitations = $stmt->fetchAll();

        // Join requests sent by this student.

        $stmt = $pdo->prepare("
            SELECT
                r.id,
                r.team_id,
                r.created_at,
                t.team_name
            FROM student_team_join_requests r
            INNER JOIN student_teams t
                ON t.id = r.team_id
            WHERE r.student_id = :student_id
              AND r.request_status = 'pending'
              AND t.team_status = 'active'
            ORDER BY r.created_at DESC
        ");

        $stmt->execute([
            'student_id' => $studentId
        ]);

        $outgoingJoinRequests = $stmt->fetchAll();

        teamJson(200, [
            'success' => true,

            'student' => [
                'id' => (int) $student['id'],
                'username' => $student['username'],
                'full_name' => $student['full_name']
            ],

            'team' => $team ?: null,
            'members' => $members,

            'incoming_invitations' => $incomingInvitations,
            'outgoing_invitations' => $outgoingInvitations,

            'incoming_join_requests' => $incomingJoinRequests,
            'outgoing_join_requests' => $outgoingJoinRequests
        ]);

    } catch (Throwable $e) {
        error_log('[Foundev Team] GET: ' . $e->getMessage());
        teamError(500, 'Unable to load team information.');
    }
}

/* =========================================================
   8. POST ACTIONS
========================================================= */

$input = teamReadInput();
$action = teamString($input['action'] ?? '', 50);

try {

    /* -----------------------------------------------------
       CREATE TEAM
    ----------------------------------------------------- */

    if ($action === 'create_team') {
        $teamName = teamString($input['team_name'] ?? '', 80);

        if ($teamName === '') {
            teamError(422, 'Please enter a team name.');
        }

        $pdo->beginTransaction();

        if (teamGetMembership($pdo, (int) $studentId)) {
            throw new DomainException('You already belong to an active team.');
        }

        $stmt = $pdo->prepare("
            INSERT INTO student_teams (
                institution_id,
                leader_student_id,
                team_name
            ) VALUES (
                :institution_id,
                :leader_student_id,
                :team_name
            )
        ");

        $stmt->execute([
            'institution_id' => $institutionId,
            'leader_student_id' => $studentId,
            'team_name' => $teamName
        ]);

        $teamId = (int) $pdo->lastInsertId();

        $stmt = $pdo->prepare("
            INSERT INTO student_team_members (
                team_id,
                student_id,
                member_role,
                membership_status
            ) VALUES (
                :team_id,
                :student_id,
                'leader',
                'active'
            )
        ");

        $stmt->execute([
            'team_id' => $teamId,
            'student_id' => $studentId
        ]);

        $pdo->commit();

        teamJson(201, [
            'success' => true,
            'message' => 'Your team has been created.',
            'team' => teamGetDetails($pdo, $teamId)
        ]);
    }

    /* -----------------------------------------------------
       SEARCH STUDENT BY USERNAME
    ----------------------------------------------------- */

    
/* -----------------------------------------------------
   SEARCH STUDENT BY USERNAME OR EMAIL
----------------------------------------------------- */

if ($action === 'search_student') {

    $search = teamString($input['username'] ?? '', 150);

    if ($search === '') {
        teamError(422, 'Enter a student username or email address.');
    }

    $stmt = $pdo->prepare("
        SELECT
            id,
            username,
            full_name,
            email
        FROM institute_students
        WHERE institution_id = :institution_id
          AND account_status = 'active'
          AND id <> :student_id
          AND (
                LOWER(TRIM(username)) = LOWER(:username)
                OR LOWER(TRIM(email)) = LOWER(:email)
          )
        LIMIT 1
    ");

    $stmt->execute([
        'institution_id' => $institutionId,
        'student_id' => $studentId,
        'username' => $search,
        'email' => $search
    ]);

    $found = $stmt->fetch();

    if (!$found) {
        teamError(
            404,
            'No active student found. Check the username or email address.'
        );
    }

    teamJson(200, [
        'success' => true,
        'student' => [
            'id' => (int) $found['id'],
            'username' => $found['username'],
            'full_name' => $found['full_name'],
            'email' => $found['email']
        ]
    ]);
}


    /* -----------------------------------------------------
       SEND TEAM INVITATION
    ----------------------------------------------------- */

    if ($action === 'invite_student') {
        $inviteeId = teamId($input['student_id'] ?? null);

        if (!$inviteeId) {
            teamError(422, 'Invalid student.');
        }

        $membership = teamGetMembership($pdo, (int) $studentId);

        if (!$membership) {
            teamError(403, 'Create a team before inviting students.');
        }

        teamRequireLeader($membership, (int) $studentId);

        $teamId = (int) $membership['team_id'];

        $pdo->beginTransaction();

        $stmt = $pdo->prepare("
            SELECT id
            FROM student_teams
            WHERE id = :team_id
              AND team_status = 'active'
            FOR UPDATE
        ");

        $stmt->execute(['team_id' => $teamId]);

        if (!$stmt->fetch()) {
            throw new DomainException('This team is no longer active.');
        }

        if (teamCountMembers($pdo, $teamId) >= 3) {
            throw new DomainException('Your team already has three members.');
        }

        if ($inviteeId === (int) $studentId) {
            throw new DomainException('You cannot invite yourself.');
        }

        $stmt = $pdo->prepare("
            SELECT id
            FROM institute_students
            WHERE id = :student_id
              AND institution_id = :institution_id
              AND account_status = 'active'
            LIMIT 1
        ");

        $stmt->execute([
            'student_id' => $inviteeId,
            'institution_id' => $institutionId
        ]);

        if (!$stmt->fetch()) {
            throw new DomainException('Student is not active in your institution.');
        }

        if (teamGetMembership($pdo, $inviteeId)) {
            throw new DomainException('This student already belongs to a team.');
        }

        $stmt = $pdo->prepare("
            INSERT INTO student_team_invitations (
                team_id,
                inviter_student_id,
                invitee_student_id,
                invitation_status,
                expires_at
            ) VALUES (
                :team_id,
                :inviter_id,
                :invitee_id,
                'pending',
                DATE_ADD(NOW(), INTERVAL 7 DAY)
            )
            ON DUPLICATE KEY UPDATE
                inviter_student_id = VALUES(inviter_student_id),
                invitation_status = 'pending',
                responded_at = NULL,
                expires_at = DATE_ADD(NOW(), INTERVAL 7 DAY)
        ");

        $stmt->execute([
            'team_id' => $teamId,
            'inviter_id' => $studentId,
            'invitee_id' => $inviteeId
        ]);

        $pdo->commit();

        teamJson(200, [
            'success' => true,
            'message' => 'Team invitation sent.'
        ]);
    }

    /* -----------------------------------------------------
       ACCEPT OR DECLINE INVITATION
    ----------------------------------------------------- */

    if ($action === 'respond_invitation') {
        $invitationId = teamId($input['invitation_id'] ?? null);
        $decision = teamString($input['decision'] ?? '', 20);

        if (
            !$invitationId ||
            !in_array($decision, ['accept', 'decline'], true)
        ) {
            teamError(422, 'Invalid invitation response.');
        }

        $pdo->beginTransaction();

        $stmt = $pdo->prepare("
            SELECT
                i.*,
                t.institution_id,
                t.team_status
            FROM student_team_invitations i
            INNER JOIN student_teams t
                ON t.id = i.team_id
            WHERE i.id = :invitation_id
              AND i.invitee_student_id = :student_id
            FOR UPDATE
        ");

        $stmt->execute([
            'invitation_id' => $invitationId,
            'student_id' => $studentId
        ]);

        $invitation = $stmt->fetch();

        if (
            !$invitation ||
            $invitation['invitation_status'] !== 'pending' ||
            $invitation['team_status'] !== 'active' ||
            (int) $invitation['institution_id'] !== $institutionId ||
            (
                $invitation['expires_at'] !== null &&
                strtotime($invitation['expires_at']) <= time()
            )
        ) {
            throw new DomainException('This invitation is no longer available.');
        }

        if ($decision === 'accept') {
            if (teamGetMembership($pdo, (int) $studentId)) {
                throw new DomainException('You already belong to a team.');
            }

            $stmt = $pdo->prepare("
                SELECT id
                FROM student_teams
                WHERE id = :team_id
                  AND team_status = 'active'
                FOR UPDATE
            ");

            $stmt->execute([
                'team_id' => $invitation['team_id']
            ]);

            if (teamCountMembers($pdo, (int) $invitation['team_id']) >= 3) {
                throw new DomainException('This team is already full.');
            }

            $stmt = $pdo->prepare("
               INSERT INTO student_team_members (
    team_id,
    student_id,
    member_role,
    membership_status,
    joined_at,
    left_at
) VALUES (
    :team_id,
    :student_id,
    'member',
    'active',
    NOW(),
    NULL
)
ON DUPLICATE KEY UPDATE
    member_role = 'member',
    membership_status = 'active',
    joined_at = NOW(),
    left_at = NULL
            ");

            $stmt->execute([
                'team_id' => $invitation['team_id'],
                'student_id' => $studentId
            ]);

            $status = 'accepted';
        } else {
            $status = 'declined';
        }

        $stmt = $pdo->prepare("
            UPDATE student_team_invitations
            SET invitation_status = :status,
                responded_at = NOW()
            WHERE id = :invitation_id
        ");

        $stmt->execute([
            'status' => $status,
            'invitation_id' => $invitationId
        ]);

        $pdo->commit();

        teamJson(200, [
            'success' => true,
            'message' => $decision === 'accept'
                ? 'You have joined the team.'
                : 'Invitation declined.'
        ]);
    }

    /* -----------------------------------------------------
       REQUEST TO JOIN A TEAM
    ----------------------------------------------------- */

    if ($action === 'request_to_join') {
        $teamId = teamId($input['team_id'] ?? null);

        if (!$teamId) {
            teamError(422, 'Invalid team.');
        }

        if (teamGetMembership($pdo, (int) $studentId)) {
            teamError(409, 'You already belong to a team.');
        }

        $pdo->beginTransaction();

        $stmt = $pdo->prepare("
            SELECT id, institution_id, team_status
            FROM student_teams
            WHERE id = :team_id
            FOR UPDATE
        ");

        $stmt->execute(['team_id' => $teamId]);
        $targetTeam = $stmt->fetch();

        if (
            !$targetTeam ||
            $targetTeam['team_status'] !== 'active' ||
            (int) $targetTeam['institution_id'] !== $institutionId
        ) {
            throw new DomainException('Team not found in your institution.');
        }

        if (teamCountMembers($pdo, $teamId) >= 3) {
            throw new DomainException('This team is already full.');
        }

        $stmt = $pdo->prepare("
            INSERT INTO student_team_join_requests (
                team_id,
                student_id,
                request_status
            ) VALUES (
                :team_id,
                :student_id,
                'pending'
            )
            ON DUPLICATE KEY UPDATE
                request_status = 'pending',
                responded_at = NULL
        ");

        $stmt->execute([
            'team_id' => $teamId,
            'student_id' => $studentId
        ]);

        $pdo->commit();

        teamJson(200, [
            'success' => true,
            'message' => 'Your join request has been sent.'
        ]);
    }

    /* -----------------------------------------------------
       LEADER ACCEPTS OR REJECTS JOIN REQUEST
    ----------------------------------------------------- */

    if ($action === 'respond_join_request') {
        $requestId = teamId($input['request_id'] ?? null);
        $decision = teamString($input['decision'] ?? '', 20);

        if (
            !$requestId ||
            !in_array($decision, ['accept', 'reject'], true)
        ) {
            teamError(422, 'Invalid join request response.');
        }

        $membership = teamGetMembership($pdo, (int) $studentId);

        if (!$membership) {
            teamError(403, 'You are not part of an active team.');
        }

        teamRequireLeader($membership, (int) $studentId);

        $teamId = (int) $membership['team_id'];

        $pdo->beginTransaction();

        $stmt = $pdo->prepare("
            SELECT id
            FROM student_teams
            WHERE id = :team_id
              AND team_status = 'active'
            FOR UPDATE
        ");

        $stmt->execute(['team_id' => $teamId]);

        $stmt = $pdo->prepare("
            SELECT
                r.*,
                s.institution_id,
                s.account_status
            FROM student_team_join_requests r
            INNER JOIN institute_students s
                ON s.id = r.student_id
            WHERE r.id = :request_id
              AND r.team_id = :team_id
            FOR UPDATE
        ");

        $stmt->execute([
            'request_id' => $requestId,
            'team_id' => $teamId
        ]);

        $request = $stmt->fetch();

        if (
            !$request ||
            $request['request_status'] !== 'pending'
        ) {
            throw new DomainException('This join request is no longer pending.');
        }

        if ($decision === 'accept') {
            if (
                (int) $request['institution_id'] !== $institutionId ||
                strtolower((string) $request['account_status']) !== 'active'
            ) {
                throw new DomainException('This student is no longer eligible.');
            }

            if (teamCountMembers($pdo, $teamId) >= 3) {
                throw new DomainException('Your team already has three members.');
            }

            if (teamGetMembership($pdo, (int) $request['student_id'])) {
                throw new DomainException('This student already belongs to a team.');
            }

            $stmt = $pdo->prepare("
                INSERT INTO student_team_members (
                    team_id,
                    student_id,
                    member_role,
                    membership_status
                ) VALUES (
                    :team_id,
                    :student_id,
                    'member',
                    'active'
                )
            ");

            $stmt->execute([
                'team_id' => $teamId,
                'student_id' => $request['student_id']
            ]);

            $status = 'accepted';
        } else {
            $status = 'rejected';
        }

        $stmt = $pdo->prepare("
            UPDATE student_team_join_requests
            SET request_status = :status,
                responded_at = NOW()
            WHERE id = :request_id
        ");

        $stmt->execute([
            'status' => $status,
            'request_id' => $requestId
        ]);

        $pdo->commit();

        teamJson(200, [
            'success' => true,
            'message' => $decision === 'accept'
                ? 'Student has joined your team.'
                : 'Join request rejected.'
        ]);
    }

    /* -----------------------------------------------------
       CANCEL JOIN REQUEST
    ----------------------------------------------------- */

    if ($action === 'cancel_join_request') {
        $requestId = teamId($input['request_id'] ?? null);

        if (!$requestId) {
            teamError(422, 'Invalid join request.');
        }

        $stmt = $pdo->prepare("
            UPDATE student_team_join_requests
            SET request_status = 'cancelled',
                responded_at = NOW()
            WHERE id = :request_id
              AND student_id = :student_id
              AND request_status = 'pending'
        ");

        $stmt->execute([
            'request_id' => $requestId,
            'student_id' => $studentId
        ]);

        if ($stmt->rowCount() === 0) {
            teamError(404, 'Pending join request not found.');
        }

        teamJson(200, [
            'success' => true,
            'message' => 'Join request cancelled.'
        ]);
    }

    /* -----------------------------------------------------
       LEAVE TEAM
    ----------------------------------------------------- */

    if ($action === 'leave_team') {
        $membership = teamGetMembership($pdo, (int) $studentId);

        if (!$membership) {
            teamError(404, 'You are not currently in a team.');
        }

        if ((int) $membership['leader_student_id'] === (int) $studentId) {
            teamError(
                403,
                'The Team Leader cannot leave. Team dissolution or leadership transfer is required.'
            );
        }

        $stmt = $pdo->prepare("
            UPDATE student_team_members
            SET membership_status = 'left',
                left_at = NOW()
            WHERE id = :membership_id
              AND student_id = :student_id
              AND membership_status = 'active'
        ");

        $stmt->execute([
            'membership_id' => $membership['membership_id'],
            'student_id' => $studentId
        ]);

        teamJson(200, [
            'success' => true,
            'message' => 'You have left the team.'
        ]);
    }

    /* -----------------------------------------------------
       LEADER REMOVES MEMBER
    ----------------------------------------------------- */

    if ($action === 'remove_member') {
        $memberId = teamId($input['student_id'] ?? null);

        if (!$memberId) {
            teamError(422, 'Invalid team member.');
        }

        $membership = teamGetMembership($pdo, (int) $studentId);

        if (!$membership) {
            teamError(403, 'You are not part of an active team.');
        }

        teamRequireLeader($membership, (int) $studentId);

        if ($memberId === (int) $studentId) {
            teamError(403, 'The Team Leader cannot remove themselves.');
        }

        $stmt = $pdo->prepare("
            UPDATE student_team_members
            SET membership_status = 'removed',
                left_at = NOW()
            WHERE team_id = :team_id
              AND student_id = :student_id
              AND membership_status = 'active'
              AND member_role = 'member'
        ");

        $stmt->execute([
            'team_id' => $membership['team_id'],
            'student_id' => $memberId
        ]);

        if ($stmt->rowCount() === 0) {
            teamError(404, 'Active team member not found.');
        }

        teamJson(200, [
            'success' => true,
            'message' => 'Team member removed.'
        ]);
    }

    teamError(400, 'Unknown team action.');

} catch (DomainException $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }

    teamError(422, $e->getMessage());

} catch (PDOException $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }

    error_log('[Foundev Team] Database error: ' . $e->getMessage());

    if ($e->getCode() === '23000') {
        teamError(409, 'This action conflicts with an existing team membership or request.');
    }

    teamError(500, 'A database error occurred.');

} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }

    error_log('[Foundev Team] Unexpected error: ' . $e->getMessage());

    teamError(500, 'Unable to complete the team action.');
}
