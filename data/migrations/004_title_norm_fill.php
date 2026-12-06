<?php
// Fill title_norm (003) for every work that doesn't have it. PHP, not SQL, so the stored value
// comes from the same normTitle() that new works use.
return function (PDO $pdo) {
    $rows = $pdo->query("SELECT id, title FROM works WHERE title_norm IS NULL")->fetchAll(PDO::FETCH_ASSOC);
    $set = $pdo->prepare("UPDATE works SET title_norm = ? WHERE id = ?");
    foreach ($rows as $r) $set->execute([normTitle($r['title']), $r['id']]);
};
