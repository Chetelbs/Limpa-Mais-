<?php
// Ativar compressão Gzip se suportada pelo servidor/cliente
if (!ob_start("ob_gzhandler")) {
    ob_start();
}

header('Content-Type: application/json');
header('Access-Control-Allow-Origin: *');

$cacheFile = dirname(__DIR__) . '/db/products_cache.json';

// Se o cache existir, serve diretamente
if (file_exists($cacheFile)) {
    echo file_get_contents($cacheFile);
    exit;
}

require_once dirname(__DIR__) . '/admin/db.php';

try {
    // Buscar todos os produtos ordenados pelo ID decrescente (mais recentes primeiro)
    $stmt = $pdo->prepare("SELECT * FROM products ORDER BY id DESC");
    $stmt->execute();
    $products = $stmt->fetchAll();

    // Formatar tipos de dados para JSON
    foreach ($products as &$product) {
        $product['id'] = (int)$product['id'];
        $product['price'] = (float)$product['price'];
        $product['stock'] = (int)$product['stock'];
    }

    $jsonResult = json_encode($products, JSON_UNESCAPED_UNICODE);
    
    // Salvar resultado no cache para as próximas requisições
    @file_put_contents($cacheFile, $jsonResult);

    echo $jsonResult;
} catch (PDOException $e) {
    http_response_code(500);
    echo json_encode(['error' => 'Falha ao buscar produtos: ' . $e->getMessage()]);
}
?>
