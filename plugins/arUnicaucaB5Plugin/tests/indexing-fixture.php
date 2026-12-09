<?php

/*
 * Apoyo de tests/test-indexing.sh. Se ejecuta con `php symfony tools:run` y se controla por variables de entorno:
 *   INDEXING_MODE=counts                  -> "published=N static=M"
 *   INDEXING_MODE=sample                  -> slug de una descripción publicada sin hijas (INDEXING_SLUG lo fuerza)
 *   INDEXING_MODE=state                   -> "<statusId> <updated_at>" de INDEXING_SLUG
 *   INDEXING_MODE=publish|unpublish       -> cambia el estado de INDEXING_SLUG
 *   INDEXING_MODE=restore (INDEXING_STATUS=<statusId>) -> deja INDEXING_SLUG en ese estado
 *
 * Los modos que modifican datos (publish, unpublish, restore) SOLO funcionan con INDEXING_TEST_MUTATE=1: son para entornos
 * de ensayo. Cambian únicamente la fila de estado de publicación (y el índice de búsqueda) con SQL directo, sin pasar por
 * save(): no tocan `updated_at`, no generan auditoría y se deshacen exactamente con `restore`.
 */
$mode = (string) getenv('INDEXING_MODE');
$slug = (string) getenv('INDEXING_SLUG');
$conn = Propel::getConnection();

$state = function (string $slug) use ($conn): ?array {
    $st = $conn->prepare('SELECT SS.status_id, O.updated_at FROM information_object IO JOIN slug S ON S.object_id = IO.id JOIN object O ON O.id = IO.id JOIN status SS ON SS.object_id = IO.id AND SS.type_id = ? WHERE S.slug = ?');
    $st->execute([QubitTerm::STATUS_TYPE_PUBLICATION_ID, $slug]);
    $row = $st->fetch(PDO::FETCH_NUM);

    return false === $row ? null : $row;
};

if ('counts' === $mode) {
    $published = (int) $conn->query(sprintf('SELECT COUNT(*) FROM information_object IO JOIN status SS ON SS.object_id = IO.id WHERE SS.status_id = %d AND IO.id != %d', QubitTerm::PUBLICATION_STATUS_PUBLISHED_ID, QubitInformationObject::ROOT_ID))->fetchColumn();
    $static = (int) $conn->query("SELECT COUNT(*) FROM static_page ST JOIN slug S ON S.object_id = ST.id WHERE S.slug IN ('home', 'about', 'privacy')")->fetchColumn();
    echo "published=$published static=$static\n";
} elseif ('sample' === $mode) {
    if ('' === $slug) {
        $slug = (string) $conn->query(sprintf('SELECT S.slug FROM information_object IO JOIN slug S ON S.object_id = IO.id JOIN status SS ON SS.object_id = IO.id WHERE SS.status_id = %d AND IO.id > 1 AND IO.parent_id != 1 AND NOT EXISTS (SELECT 1 FROM information_object C WHERE C.parent_id = IO.id) ORDER BY IO.id LIMIT 1', QubitTerm::PUBLICATION_STATUS_PUBLISHED_ID))->fetchColumn();
    }
    echo "$slug\n";
} elseif ('state' === $mode) {
    $row = $state($slug);
    if (null === $row) {
        fwrite(STDERR, "No existe la descripción $slug\n");
        exit(1);
    }
    echo $row[0].' '.$row[1]."\n";
} elseif (in_array($mode, ['publish', 'unpublish', 'restore'], true)) {
    if ('1' !== getenv('INDEXING_TEST_MUTATE')) {
        fwrite(STDERR, "Modo $mode rechazado: cambia el estado de una descripción y solo se permite en un entorno de ensayo (INDEXING_TEST_MUTATE=1).\n");
        exit(2);
    }
    $resource = QubitInformationObject::getBySlug($slug);
    if (!isset($resource) || null === $state($slug)) {
        fwrite(STDERR, "No existe la descripción $slug o no tiene estado de publicación\n");
        exit(1);
    }
    $statusId = ['publish' => QubitTerm::PUBLICATION_STATUS_PUBLISHED_ID, 'unpublish' => QubitTerm::PUBLICATION_STATUS_DRAFT_ID][$mode] ?? (int) getenv('INDEXING_STATUS');
    if (!in_array($statusId, [QubitTerm::PUBLICATION_STATUS_PUBLISHED_ID, QubitTerm::PUBLICATION_STATUS_DRAFT_ID], true)) {
        fwrite(STDERR, "Estado de publicación inválido: $statusId\n");
        exit(1);
    }
    $conn->prepare('UPDATE status SET status_id = ? WHERE object_id = ? AND type_id = ?')
        ->execute([$statusId, $resource->id, QubitTerm::STATUS_TYPE_PUBLICATION_ID]);
    QubitSearch::getInstance()->partialUpdate($resource, ['publicationStatusId' => $statusId]);
    echo "$slug: $mode ($statusId)\n";
} else {
    fwrite(STDERR, "INDEXING_MODE desconocido\n");
    exit(1);
}
