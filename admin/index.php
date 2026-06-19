<?php
session_start();
require_once __DIR__ . '/db.php';

// Função para converter imagem para WebP e limitar a 100KB
function convertToWebpAndLimitSize($sourcePath, $destPath, $maxSizeBytes = 102400) {
    $info = @getimagesize($sourcePath);
    $mime = $info ? $info['mime'] : '';
    
    switch ($mime) {
        case 'image/jpeg':
            $image = @imagecreatefromjpeg($sourcePath);
            break;
        case 'image/png':
            $image = @imagecreatefrompng($sourcePath);
            if ($image) {
                imagealphablending($image, true);
                imagesavealpha($image, true);
            }
            break;
        case 'image/webp':
            $image = @imagecreatefromwebp($sourcePath);
            break;
        case 'image/gif':
            $image = @imagecreatefromgif($sourcePath);
            break;
        default:
            $imgData = @file_get_contents($sourcePath);
            $image = $imgData ? @imagecreatefromstring($imgData) : false;
            break;
    }

    if (!$image) {
        return false;
    }

    // Redimensionar se exceder 1200px para economizar tamanho
    $width = imagesx($image);
    $height = imagesy($image);
    $maxDim = 1200;
    if ($width > $maxDim || $height > $maxDim) {
        if ($width > $height) {
            $newWidth = $maxDim;
            $newHeight = (int)($height * ($maxDim / $width));
        } else {
            $newHeight = $maxDim;
            $newWidth = (int)($width * ($maxDim / $height));
        }
        $resizedImage = imagecreatetruecolor($newWidth, $newHeight);
        if ($mime === 'image/png' || $mime === 'image/webp') {
            imagealphablending($resizedImage, false);
            imagesavealpha($resizedImage, true);
            $transparent = imagecolorallocatealpha($resizedImage, 255, 255, 255, 127);
            imagefilledrectangle($resizedImage, 0, 0, $newWidth, $newHeight, $transparent);
        }
        imagecopyresampled($resizedImage, $image, 0, 0, 0, 0, $newWidth, $newHeight, $width, $height);
        imagedestroy($image);
        $image = $resizedImage;
    }

    $quality = 85;
    $saved = false;
    
    // Tentar salvar com qualidade decrescente até caber em 100KB
    while ($quality >= 10) {
        ob_start();
        imagewebp($image, null, $quality);
        $webpData = ob_get_clean();
        
        if (strlen($webpData) <= $maxSizeBytes || $quality === 10) {
            file_put_contents($destPath, $webpData);
            $saved = true;
            break;
        }
        $quality -= 10;
    }

    imagedestroy($image);
    return $saved;
}


// Verificar autenticação
if (!isset($_SESSION['admin_logged_in']) || $_SESSION['admin_logged_in'] !== true) {
    header('Location: login.php');
    exit;
}

$uploadDir = dirname(__DIR__) . '/uploads/';
if (!file_exists($uploadDir)) {
    mkdir($uploadDir, 0777, true);
}

// Lógica de ações via AJAX para estoque rápido
if (isset($_GET['action']) && $_GET['action'] === 'update_stock') {
    header('Content-Type: application/json');
    $id = (int)($_POST['id'] ?? 0);
    $change = (int)($_POST['change'] ?? 0);

    try {
        $stmt = $pdo->prepare("SELECT stock FROM products WHERE id = :id");
        $stmt->execute([':id' => $id]);
        $product = $stmt->fetch();

        if ($product) {
            $newStock = max(0, $product['stock'] + $change);
            $update = $pdo->prepare("UPDATE products SET stock = :stock WHERE id = :id");
            $update->execute([':stock' => $newStock, ':id' => $id]);
            
            // Invalida o cache da API
            $cacheFile = dirname(__DIR__) . '/db/products_cache.json';
            if (file_exists($cacheFile)) {
                @unlink($cacheFile);
            }

            
            // Recalcular KPIs rápidos de estoque para retornar ao frontend
            $stmtVal = $pdo->prepare("SELECT SUM(price * stock) as total_val, COUNT(*) as total_prod FROM products");
            $stmtVal->execute();
            $kpis = $stmtVal->fetch();
            
            $stmtOut = $pdo->prepare("SELECT COUNT(*) FROM products WHERE stock = 0");
            $stmtOut->execute();
            $outStock = $stmtOut->fetchColumn();

            $stmtLow = $pdo->prepare("SELECT COUNT(*) FROM products WHERE stock > 0 AND stock <= 5");
            $stmtLow->execute();
            $lowStock = $stmtLow->fetchColumn();

            echo json_encode([
                'status' => 'success',
                'new_stock' => $newStock,
                'kpis' => [
                    'total_val' => number_format((float)($kpis['total_val'] ?? 0), 2, ',', '.'),
                    'total_prod' => (int)($kpis['total_prod'] ?? 0),
                    'out_stock' => (int)$outStock,
                    'low_stock' => (int)$lowStock
                ]
            ]);
        } else {
            http_response_code(404);
            echo json_encode(['status' => 'error', 'message' => 'Produto não encontrado.']);
        }
    } catch (PDOException $e) {
        http_response_code(500);
        echo json_encode(['status' => 'error', 'message' => $e->getMessage()]);
    }
    exit;
}

$message = '';
$error = '';

// Lógica de ações normais (Inserção, Edição, Deleção)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    
    // ── ADICIONAR PRODUTO ──
    if ($_POST['action'] === 'add') {
        $name = trim($_POST['name'] ?? '');
        $category = trim($_POST['category'] ?? '');
        if ($category === '__new__') {
            $category = trim($_POST['new_category'] ?? '');
        }
        if ($category === '') {
            $category = 'Outros';
        }
        $price = (float)str_replace(',', '.', $_POST['price'] ?? '0');
        $stock = (int)($_POST['stock'] ?? 0);
        $description = trim($_POST['description'] ?? '');
        $imageUrl = '';

        // Lidar com Upload de Imagem
        if (isset($_FILES['image']) && $_FILES['image']['error'] === UPLOAD_ERR_OK) {
            $fileTmpPath = $_FILES['image']['tmp_name'];
            $fileName = $_FILES['image']['name'];
            $fileExtension = strtolower(pathinfo($fileName, PATHINFO_EXTENSION));
            $allowedExtensions = ['jpg', 'jpeg', 'png', 'webp', 'avif'];

            if (in_array($fileExtension, $allowedExtensions)) {
                // Sempre salvar como webp
                $newFileName = md5(time() . $fileName) . '.webp';
                $destPath = $uploadDir . $newFileName;

                if (convertToWebpAndLimitSize($fileTmpPath, $destPath)) {
                    $imageUrl = 'uploads/' . $newFileName;
                } else {
                    // Fallback se a conversão falhar
                    $newFileNameFallback = md5(time() . $fileName) . '.' . $fileExtension;
                    if (move_uploaded_file($fileTmpPath, $uploadDir . $newFileNameFallback)) {
                        $imageUrl = 'uploads/' . $newFileNameFallback;
                    } else {
                        $error = 'Erro ao processar e salvar a imagem.';
                    }
                }
            } else {
                $error = 'Formato de imagem não suportado (apenas JPG, PNG, WEBP, AVIF).';
            }
        }

        if ($error === '') {
            try {
                $stmt = $pdo->prepare("INSERT INTO products (name, category, price, stock, description, image_url) VALUES (:name, :category, :price, :stock, :description, :image_url)");
                $stmt->execute([
                    ':name' => $name,
                    ':category' => $category,
                    ':price' => $price,
                    ':stock' => $stock,
                    ':description' => $description,
                    ':image_url' => $imageUrl
                ]);
                
                // Invalida o cache da API
                $cacheFile = dirname(__DIR__) . '/db/products_cache.json';
                if (file_exists($cacheFile)) {
                    @unlink($cacheFile);
                }
                
                $message = 'Produto cadastrado com sucesso!';
            } catch (PDOException $e) {
                $error = 'Erro ao cadastrar produto: ' . $e->getMessage();
            }
        }
    }

    // ── EDITAR PRODUTO ──
    if ($_POST['action'] === 'edit') {
        $id = (int)($_POST['id'] ?? 0);
        $name = trim($_POST['name'] ?? '');
        $category = trim($_POST['category'] ?? '');
        if ($category === '__new__') {
            $category = trim($_POST['new_category'] ?? '');
        }
        if ($category === '') {
            $category = 'Outros';
        }
        $price = (float)str_replace(',', '.', $_POST['price'] ?? '0');
        $stock = (int)($_POST['stock'] ?? 0);
        $description = trim($_POST['description'] ?? '');
        
        try {
            // Obter imagem atual
            $stmtImg = $pdo->prepare("SELECT image_url FROM products WHERE id = :id");
            $stmtImg->execute([':id' => $id]);
            $currentImg = $stmtImg->fetchColumn() ?: '';
            $imageUrl = $currentImg;

            // Se uma nova imagem foi enviada
            if (isset($_FILES['image']) && $_FILES['image']['error'] === UPLOAD_ERR_OK) {
                $fileTmpPath = $_FILES['image']['tmp_name'];
                $fileName = $_FILES['image']['name'];
                $fileExtension = strtolower(pathinfo($fileName, PATHINFO_EXTENSION));
                $allowedExtensions = ['jpg', 'jpeg', 'png', 'webp', 'avif'];

                if (in_array($fileExtension, $allowedExtensions)) {
                    // Sempre salvar como webp
                    $newFileName = md5(time() . $fileName) . '.webp';
                    $destPath = $uploadDir . $newFileName;

                    if (convertToWebpAndLimitSize($fileTmpPath, $destPath)) {
                        $imageUrl = 'uploads/' . $newFileName;
                        
                        // Excluir a imagem antiga localmente se existir e for um upload local
                        if ($currentImg !== '' && strpos($currentImg, 'uploads/') === 0 && file_exists(dirname(__DIR__) . '/' . $currentImg)) {
                            @unlink(dirname(__DIR__) . '/' . $currentImg);
                        }
                    } else {
                        // Fallback se a conversão falhar
                        $newFileNameFallback = md5(time() . $fileName) . '.' . $fileExtension;
                        if (move_uploaded_file($fileTmpPath, $uploadDir . $newFileNameFallback)) {
                            $imageUrl = 'uploads/' . $newFileNameFallback;
                            if ($currentImg !== '' && strpos($currentImg, 'uploads/') === 0 && file_exists(dirname(__DIR__) . '/' . $currentImg)) {
                                @unlink(dirname(__DIR__) . '/' . $currentImg);
                            }
                        } else {
                            $error = 'Erro ao processar e salvar a nova imagem.';
                        }
                    }
                } else {
                    $error = 'Formato de imagem não suportado.';
                }
            }

            if ($error === '') {
                $stmt = $pdo->prepare("UPDATE products SET name = :name, category = :category, price = :price, stock = :stock, description = :description, image_url = :image_url WHERE id = :id");
                $stmt->execute([
                    ':name' => $name,
                    ':category' => $category,
                    ':price' => $price,
                    ':stock' => $stock,
                    ':description' => $description,
                    ':image_url' => $imageUrl,
                    ':id' => $id
                ]);
                
                // Invalida o cache da API
                $cacheFile = dirname(__DIR__) . '/db/products_cache.json';
                if (file_exists($cacheFile)) {
                    @unlink($cacheFile);
                }
                
                $message = 'Produto atualizado com sucesso!';
            }
        } catch (PDOException $e) {
            $error = 'Erro ao atualizar produto: ' . $e->getMessage();
        }
    }

    // ── EXCLUIR PRODUTO ──
    if ($_POST['action'] === 'delete') {
        $id = (int)($_POST['id'] ?? 0);
        
        try {
            // Obter imagem para remover o arquivo
            $stmtImg = $pdo->prepare("SELECT image_url FROM products WHERE id = :id");
            $stmtImg->execute([':id' => $id]);
            $img = $stmtImg->fetchColumn();

            $stmt = $pdo->prepare("DELETE FROM products WHERE id = :id");
            $stmt->execute([':id' => $id]);

            // Invalida o cache da API
            $cacheFile = dirname(__DIR__) . '/db/products_cache.json';
            if (file_exists($cacheFile)) {
                @unlink($cacheFile);
            }

            if ($img !== '' && strpos($img, 'uploads/') === 0 && file_exists(dirname(__DIR__) . '/' . $img)) {
                unlink(dirname(__DIR__) . '/' . $img);
            }
            $message = 'Produto excluído com sucesso!';
        } catch (PDOException $e) {
            $error = 'Erro ao excluir produto: ' . $e->getMessage();
        }
    }
}

// Buscar todos os produtos do banco
try {
    $stmt = $pdo->prepare("SELECT * FROM products ORDER BY id DESC");
    $stmt->execute();
    $products = $stmt->fetchAll();

    // Obter estatísticas do banco
    $totalProducts = count($products);
    
    $outOfStock = 0;
    $lowStock = 0;
    $stockValue = 0.0;
    $categories = [];

    foreach ($products as $p) {
        $stockValue += ((float)$p['price'] * (int)$p['stock']);
        if ((int)$p['stock'] === 0) {
            $outOfStock++;
        } elseif ((int)$p['stock'] <= 5) {
            $lowStock++;
        }
        if (!in_array($p['category'], $categories)) {
            $categories[] = $p['category'];
        }
    }
    // Categorias padrão mescladas com as existentes no banco
    $displayCategories = array_unique(array_merge(['Desinfetante', 'Sabão', 'Acessórios', 'Outros'], $categories));
} catch (PDOException $e) {
    die("Erro ao carregar dados do painel: " . $e->getMessage());
}
?>
<!DOCTYPE html>
<html lang="pt-br">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Limpa Mais — Painel Administrativo</title>
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&family=Outfit:wght@600;700;800&display=swap" rel="stylesheet">
  <style>
    :root {
      --primary: #2b59ff;
      --primary-dark: #1e40af;
      --secondary: #00b4d8;
      --accent: #ef4444;
      --green-wa: #25d366;
      --bg-body: #f4f7ff;
      --bg-white: #ffffff;
      --bg-dark: #071528;
      --text-main: #0d1b2a;
      --text-muted: #4b5f78;
      --border: #dde4f0;
      --radius: 12px;
      --shadow: 0 4px 20px rgba(43, 89, 255, 0.06);
      --transition: all 0.3s cubic-bezier(0.4, 0, 0.2, 1);
    }

    * {
      margin: 0;
      padding: 0;
      box-sizing: border-box;
    }

    body {
      font-family: 'Inter', sans-serif;
      background-color: var(--bg-body);
      color: var(--text-main);
      padding-bottom: 60px;
    }

    header {
      background-color: var(--bg-dark);
      color: #fff;
      padding: 16px 20px;
      display: flex;
      justify-content: space-between;
      align-items: center;
      position: sticky;
      top: 0;
      z-index: 100;
      box-shadow: 0 4px 20px rgba(0, 0, 0, 0.15);
    }

    .header-brand {
      display: flex;
      align-items: center;
      gap: 10px;
    }

    .logo-badge {
      background: var(--primary);
      padding: 6px;
      border-radius: 8px;
      display: inline-flex;
    }

    .logo-badge svg {
      width: 22px;
      height: 22px;
    }

    .logo-title {
      font-family: 'Outfit', sans-serif;
      font-size: 1.2rem;
      font-weight: 800;
      text-transform: uppercase;
      letter-spacing: -0.01em;
    }

    .user-info {
      display: flex;
      align-items: center;
      gap: 12px;
      font-size: 0.85rem;
    }

    .btn-logout {
      background: rgba(255, 255, 255, 0.08);
      border: 1px solid rgba(255, 255, 255, 0.15);
      color: #fff;
      padding: 6px 12px;
      border-radius: 6px;
      cursor: pointer;
      text-decoration: none;
      transition: var(--transition);
      font-weight: 500;
    }

    .btn-logout:hover {
      background: var(--accent);
      border-color: var(--accent);
    }

    .container {
      max-width: 900px;
      margin: 24px auto 0;
      padding: 0 16px;
    }

    /* Message Alerts */
    .alert-msg {
      padding: 12px 16px;
      border-radius: var(--radius);
      font-size: 0.9rem;
      margin-bottom: 20px;
      display: flex;
      align-items: center;
      gap: 10px;
    }
    .alert-msg.success {
      background-color: #d1e7dd;
      color: #0f5132;
      border: 1px solid #badbcc;
    }
    .alert-msg.error {
      background-color: #f8d7da;
      color: #842029;
      border: 1px solid #f5c2c7;
    }

    /* KPIs Grid */
    .kpis-grid {
      display: grid;
      grid-template-columns: repeat(2, 1fr);
      gap: 12px;
      margin-bottom: 24px;
    }

    @media (min-width: 600px) {
      .kpis-grid {
        grid-template-columns: repeat(4, 1fr);
      }
    }

    .kpi-card {
      background-color: var(--bg-white);
      border-radius: var(--radius);
      padding: 16px;
      box-shadow: var(--shadow);
      border: 1px solid var(--border);
      display: flex;
      flex-direction: column;
    }

    .kpi-title {
      font-size: 0.75rem;
      color: var(--text-muted);
      text-transform: uppercase;
      font-weight: 600;
      margin-bottom: 6px;
    }

    .kpi-value {
      font-family: 'Outfit', sans-serif;
      font-size: 1.4rem;
      font-weight: 800;
      color: var(--text-main);
    }

    .kpi-value.val {
      color: var(--primary);
    }
    .kpi-value.alert-val {
      color: var(--accent);
    }

    /* Control Panel Section */
    .action-bar {
      display: flex;
      flex-direction: column;
      gap: 12px;
      margin-bottom: 20px;
    }

    @media (min-width: 600px) {
      .action-bar {
        flex-direction: row;
        justify-content: space-between;
        align-items: center;
      }
    }

    .btn-add {
      background-color: var(--primary);
      color: #fff;
      border: none;
      padding: 12px 20px;
      border-radius: 50px;
      font-weight: 600;
      font-size: 0.9rem;
      cursor: pointer;
      display: inline-flex;
      align-items: center;
      justify-content: center;
      gap: 8px;
      box-shadow: 0 4px 12px rgba(43, 89, 255, 0.2);
      transition: var(--transition);
    }

    .btn-add:hover {
      background-color: var(--primary-dark);
      transform: translateY(-1px);
    }

    .search-filter-wrapper {
      display: flex;
      gap: 8px;
      width: 100%;
    }

    @media (min-width: 600px) {
      .search-filter-wrapper {
        width: 320px;
      }
    }

    .search-input {
      flex: 1;
      border: 1px solid var(--border);
      border-radius: 50px;
      padding: 10px 16px;
      font-size: 0.9rem;
      outline: none;
      background-color: var(--bg-white);
      transition: var(--transition);
    }

    .search-input:focus {
      border-color: var(--primary);
      box-shadow: 0 0 0 3px rgba(43, 89, 255, 0.1);
    }

    .category-pills {
      display: flex;
      gap: 6px;
      overflow-x: auto;
      padding-bottom: 8px;
      margin-bottom: 16px;
      scroll-scrollbar-width: none;
    }
    .category-pills::-webkit-scrollbar {
      display: none;
    }

    .pill {
      background-color: rgba(43, 89, 255, 0.05);
      border: 1px solid rgba(43, 89, 255, 0.1);
      color: var(--text-muted);
      padding: 6px 14px;
      border-radius: 50px;
      font-size: 0.8rem;
      font-weight: 500;
      white-space: nowrap;
      cursor: pointer;
      transition: var(--transition);
    }

    .pill.active {
      background-color: var(--primary);
      border-color: var(--primary);
      color: #fff;
    }

    /* Product Cards (Mobile First) */
    .products-list {
      display: flex;
      flex-direction: column;
      gap: 12px;
    }

    .product-row {
      background-color: var(--bg-white);
      border: 1px solid var(--border);
      border-radius: var(--radius);
      padding: 12px;
      display: flex;
      align-items: center;
      gap: 12px;
      box-shadow: var(--shadow);
      position: relative;
    }

    .prod-thumb {
      width: 64px;
      height: 64px;
      border-radius: 8px;
      background-size: cover;
      background-position: center;
      background-color: #f0f2f5;
      flex-shrink: 0;
    }

    .prod-details {
      flex: 1;
      min-width: 0;
    }

    .prod-cat {
      font-size: 0.7rem;
      font-weight: 700;
      text-transform: uppercase;
      color: var(--secondary);
      display: block;
      margin-bottom: 2px;
    }

    .prod-name {
      font-size: 0.95rem;
      font-weight: 700;
      color: var(--text-main);
      white-space: nowrap;
      overflow: hidden;
      text-overflow: ellipsis;
      margin-bottom: 4px;
    }

    .prod-price {
      font-size: 0.9rem;
      font-weight: 700;
      color: var(--primary);
    }

    /* Stock Controller */
    .stock-controller {
      display: flex;
      align-items: center;
      background: #f0f3fa;
      border-radius: 8px;
      padding: 4px;
      gap: 6px;
      margin-left: auto;
    }

    .stock-btn {
      width: 24px;
      height: 24px;
      border-radius: 6px;
      background-color: #ffffff;
      border: 1px solid #d3dbe9;
      color: var(--text-main);
      font-weight: 800;
      cursor: pointer;
      display: flex;
      align-items: center;
      justify-content: center;
      font-size: 0.9rem;
      user-select: none;
      transition: var(--transition);
    }

    .stock-btn:hover {
      background-color: var(--primary);
      color: #ffffff;
      border-color: var(--primary);
    }

    .stock-value {
      font-size: 0.85rem;
      font-weight: 700;
      width: 20px;
      text-align: center;
    }

    .stock-value.low {
      color: var(--accent);
    }

    /* Action triggers */
    .prod-actions {
      display: flex;
      flex-direction: column;
      gap: 6px;
    }

    .action-icon-btn {
      background: none;
      border: none;
      cursor: pointer;
      padding: 6px;
      border-radius: 6px;
      color: var(--text-muted);
      transition: var(--transition);
    }

    .action-icon-btn:hover.edit {
      color: var(--primary);
      background-color: rgba(43, 89, 255, 0.08);
    }

    .action-icon-btn:hover.delete {
      color: var(--accent);
      background-color: rgba(239, 68, 68, 0.08);
    }

    /* MODAL STYLES */
    .modal {
      position: fixed;
      inset: 0;
      background: rgba(7, 21, 40, 0.6);
      backdrop-filter: blur(8px);
      display: none;
      align-items: flex-start; /* Ajustado para alinhar ao topo e permitir rolagem */
      justify-content: center;
      z-index: 1000;
      padding: 16px;
      overflow-y: auto; /* Permite rolar o modal em telas menores */
      animation: modalBgFade 0.3s ease forwards;
    }

    @keyframes modalBgFade {
      from { opacity: 0; }
      to { opacity: 1; }
    }

    .modal-content {
      background: var(--bg-white);
      border-radius: var(--radius);
      width: 100%;
      max-width: 450px;
      padding: 24px;
      margin: 30px auto; /* Espaçamento vertical para rolagem no mobile */
      box-shadow: 0 15px 40px rgba(0, 0, 0, 0.2);
      border: 1px solid var(--border);
      position: relative;
      animation: modalSlideUp 0.3s cubic-bezier(0.16, 1, 0.3, 1) forwards;
    }

    @keyframes modalSlideUp {
      from { transform: translateY(20px) scale(0.96); opacity: 0; }
      to { transform: translateY(0) scale(1); opacity: 1; }
    }

    .modal-header {
      display: flex;
      justify-content: space-between;
      align-items: center;
      margin-bottom: 20px;
    }

    .modal-title {
      font-family: 'Outfit', sans-serif;
      font-size: 1.25rem;
      font-weight: 700;
      color: var(--text-main);
    }

    .modal-close {
      background: none;
      border: none;
      font-size: 1.5rem;
      cursor: pointer;
      color: var(--text-light);
      line-height: 1;
    }

    /* Form Styles inside Modal */
    .form-group {
      margin-bottom: 16px;
    }

    .form-label {
      display: block;
      font-size: 0.8rem;
      font-weight: 600;
      color: var(--text-muted);
      margin-bottom: 6px;
      text-transform: uppercase;
    }

    .form-input, .form-textarea, .form-select {
      width: 100%;
      border: 1px solid var(--border);
      border-radius: 8px;
      padding: 10px 12px;
      font-size: 0.9rem;
      outline: none;
      background-color: var(--bg-white);
      font-family: inherit;
      transition: var(--transition);
      box-sizing: border-box; /* Garante tamanho correto */
    }

    .form-textarea {
      resize: vertical;
      min-width: 100%;
      max-width: 100%; /* Evita vazamento horizontal */
    }

    .form-input:focus, .form-textarea:focus, .form-select:focus {
      border-color: var(--primary);
    }

    .form-row {
      display: grid;
      grid-template-columns: 1fr 1fr;
      gap: 12px;
    }

    .btn-submit {
      width: 100%;
      background: var(--primary);
      color: #fff;
      border: none;
      border-radius: 8px;
      padding: 12px;
      font-weight: 600;
      cursor: pointer;
      font-size: 0.95rem;
      box-shadow: 0 4px 12px rgba(43, 89, 255, 0.2);
      transition: var(--transition);
    }

    .btn-submit:hover {
      background: var(--primary-dark);
    }
  </style>
</head>
<body>

  <header>
    <div class="header-brand">
      <div class="logo-badge">
        <svg viewBox="0 0 100 100" xmlns="http://www.w3.org/2000/svg">
          <g>
            <path d="M10,40 Q20,10 10,40 Q0,70 10,100" stroke="white" stroke-width="8" fill="none" opacity="0.9" />
            <path d="M30,40 Q40,10 30,40 Q20,70 30,100" stroke="white" stroke-width="8" fill="none" opacity="0.7" />
          </g>
        </svg>
      </div>
      <span class="logo-title">Limpa Mais Admin</span>
    </div>
    <div class="user-info">
      <span>Olá, <?= htmlspecialchars($_SESSION['admin_name']) ?></span>
      <a href="logout.php" class="btn-logout">Sair</a>
    </div>
  </header>

  <div class="container">
    
    <!-- Feedbacks -->
    <?php if ($message !== ''): ?>
      <div class="alert-msg success">
        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><polyline points="20 6 9 17 4 12"/></svg>
        <span><?= htmlspecialchars($message) ?></span>
      </div>
    <?php endif; ?>
    <?php if ($error !== ''): ?>
      <div class="alert-msg error">
        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/></svg>
        <span><?= htmlspecialchars($error) ?></span>
      </div>
    <?php endif; ?>

    <!-- KPIs -->
    <div class="kpis-grid">
      <div class="kpi-card">
        <span class="kpi-title">Produtos</span>
        <span class="kpi-value" id="kpi-total-prod"><?= $totalProducts ?></span>
      </div>
      <div class="kpi-card">
        <span class="kpi-title">Sem Estoque</span>
        <span class="kpi-value alert-val" id="kpi-out-stock"><?= $outOfStock ?></span>
      </div>
      <div class="kpi-card">
        <span class="kpi-title">Estoque Baixo</span>
        <span class="kpi-value alert-val" style="color:#f59e0b;" id="kpi-low-stock"><?= $lowStock ?></span>
      </div>
      <div class="kpi-card">
        <span class="kpi-title">Valor Estoque</span>
        <span class="kpi-value val" id="kpi-total-val">R$ <?= number_format($stockValue, 2, ',', '.') ?></span>
      </div>
    </div>

    <!-- Action Bar -->
    <div class="action-bar">
      <button class="btn-add" onclick="openAddModal()">
        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><line x1="12" y1="5" x2="12" y2="19"/><line x1="5" y1="12" x2="19" y2="12"/></svg>
        Adicionar Produto
      </button>
      <div class="search-filter-wrapper">
        <input type="text" id="searchInput" class="search-input" placeholder="Pesquisar produto..." oninput="filterProducts()">
      </div>
    </div>

    <!-- Category Pills -->
    <div class="category-pills">
      <span class="pill active" onclick="selectCategory('todos', this)">Todos</span>
      <?php foreach ($categories as $cat): ?>
        <span class="pill" onclick="selectCategory('<?= htmlspecialchars($cat) ?>', this)"><?= htmlspecialchars($cat) ?></span>
      <?php endforeach; ?>
    </div>

    <!-- Products List -->
    <div class="products-list" id="productsList">
      <?php if (count($products) === 0): ?>
        <div style="text-align: center; padding: 40px; color: var(--text-muted);">
          Nenhum produto cadastrado. Clique em "Adicionar Produto" para começar.
        </div>
      <?php else: ?>
        <?php foreach ($products as $p): ?>
          <div class="product-row" data-id="<?= $p['id'] ?>" data-name="<?= htmlspecialchars(strtolower($p['name'])) ?>" data-category="<?= htmlspecialchars($p['category']) ?>">
            <div class="prod-thumb" style="background-image: url('../<?= htmlspecialchars($p['image_url'] ?: 'images/photo-1584813470613-5b1c1cad3d69.avif') ?>')"></div>
            <div class="prod-details">
              <span class="prod-cat"><?= htmlspecialchars($p['category']) ?></span>
              <h3 class="prod-name"><?= htmlspecialchars($p['name']) ?></h3>
              <span class="prod-price">R$ <?= number_format($p['price'], 2, ',', '.') ?></span>
            </div>
            
            <!-- Controle Rápido de Estoque -->
            <div class="stock-controller">
              <button class="stock-btn" onclick="updateStock(<?= $p['id'] ?>, -1)">-</button>
              <span class="stock-value <?= (int)$p['stock'] <= 5 ? 'low' : '' ?>" id="stock-val-<?= $p['id'] ?>"><?= $p['stock'] ?></span>
              <button class="stock-btn" onclick="updateStock(<?= $p['id'] ?>, 1)">+</button>
            </div>

            <!-- Ações -->
            <div class="prod-actions">
              <button class="action-icon-btn edit" onclick="openEditModal(<?= htmlspecialchars(json_encode($p)) ?>)" title="Editar">
                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M11 4H4a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2v-7"/><path d="M18.5 2.5a2.121 2.121 0 1 1 3 3L12 15l-4 1 1-4Z"/></svg>
              </button>
              <button class="action-icon-btn delete" onclick="confirmDelete(<?= $p['id'] ?>, '<?= htmlspecialchars(addslashes($p['name'])) ?>')" title="Excluir">
                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="3 6 5 6 21 6"/><path d="M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6m3 0V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2"/><line x1="10" y1="11" x2="10" y2="17"/><line x1="14" y1="11" x2="14" y2="17"/></svg>
              </button>
            </div>
          </div>
        <?php endforeach; ?>
      <?php endif; ?>
    </div>
  </div>

  <!-- MODAL DE CADASTRO/EDIÇÃO -->
  <div class="modal" id="productModal">
    <div class="modal-content">
      <div class="modal-header">
        <h2 class="modal-title" id="modalTitle">Cadastrar Produto</h2>
        <button class="modal-close" onclick="closeModal()">&times;</button>
      </div>
      
      <form id="productForm" method="POST" enctype="multipart/form-data">
        <input type="hidden" name="action" id="formAction" value="add">
        <input type="hidden" name="id" id="productId" value="">

        <div class="form-group">
          <label for="p_name" class="form-label">Nome do Produto</label>
          <input type="text" id="p_name" name="name" class="form-input" required placeholder="Ex: Detergente Ypê Coco 500ml">
        </div>

        <div class="form-group">
          <label for="p_category" class="form-label">Categoria</label>
          <select id="p_category" name="category" class="form-select" required onchange="toggleNewCategoryField()">
            <?php foreach ($displayCategories as $cat): ?>
              <option value="<?= htmlspecialchars($cat) ?>"><?= htmlspecialchars($cat) ?></option>
            <?php endforeach; ?>
            <option value="__new__">+ Criar Nova Categoria...</option>
          </select>
        </div>

        <div class="form-group" id="newCategoryWrapper" style="display: none;">
          <label for="p_new_category" class="form-label">Nome da Nova Categoria</label>
          <input type="text" id="p_new_category" name="new_category" class="form-input" placeholder="Digite o nome da nova categoria">
        </div>

        <div class="form-row">
          <div class="form-group">
            <label for="p_price" class="form-label">Preço (R$)</label>
            <input type="text" id="p_price" name="price" class="form-input" required placeholder="Ex: 5,90">
          </div>
          <div class="form-group">
            <label for="p_stock" class="form-label">Estoque Inicial</label>
            <input type="number" id="p_stock" name="stock" class="form-input" required min="0" placeholder="0">
          </div>
        </div>

        <div class="form-group">
          <label for="p_description" class="form-label">Descrição</label>
          <textarea id="p_description" name="description" class="form-textarea" rows="3" placeholder="Descrição opcional..."></textarea>
        </div>

        <div class="form-group">
          <label class="form-label">Imagem do Produto</label>
          <input type="file" name="image" class="form-input" accept="image/*">
        </div>

        <button type="submit" class="btn-submit" id="btnSubmit">Salvar Produto</button>
      </form>
    </div>
  </div>

  <!-- MODAL DE CONFIRMAÇÃO DE EXCLUSÃO -->
  <div class="modal" id="deleteModal">
    <div class="modal-content" style="max-width: 380px;">
      <h2 class="modal-title" style="margin-bottom: 12px; color: var(--accent);">Excluir Produto</h2>
      <p style="font-size: 0.95rem; color: var(--text-muted); margin-bottom: 24px;">Tem certeza que deseja excluir o produto "<strong id="deleteTargetName"></strong>"? Essa ação não pode ser desfeita.</p>
      
      <form method="POST">
        <input type="hidden" name="action" value="delete">
        <input type="hidden" name="id" id="deleteProductId" value="">
        <div style="display: flex; gap: 12px;">
          <button type="button" class="btn-submit" style="background: #e2e8f0; color: #475569; box-shadow: none;" onclick="closeDeleteModal()">Cancelar</button>
          <button type="submit" class="btn-submit" style="background: var(--accent); box-shadow: 0 4px 12px rgba(239, 68, 68, 0.2);">Excluir</button>
        </div>
      </form>
    </div>
  </div>

  <script>
    let activeCategory = 'todos';

    // Abrir modal de cadastro
    function openAddModal() {
      document.getElementById('formAction').value = 'add';
      document.getElementById('productId').value = '';
      document.getElementById('modalTitle').textContent = 'Cadastrar Produto';
      document.getElementById('productForm').reset();
      
      document.getElementById('newCategoryWrapper').style.display = 'none';
      document.getElementById('p_new_category').required = false;
      
      document.getElementById('productModal').style.display = 'flex';
    }

    // Abrir modal de edição
    function openEditModal(product) {
      document.getElementById('formAction').value = 'edit';
      document.getElementById('productId').value = product.id;
      document.getElementById('modalTitle').textContent = 'Editar Produto';
      
      document.getElementById('p_name').value = product.name;
      
      document.getElementById('newCategoryWrapper').style.display = 'none';
      document.getElementById('p_new_category').required = false;
      document.getElementById('p_new_category').value = '';
      
      document.getElementById('p_category').value = product.category;
      document.getElementById('p_price').value = parseFloat(product.price).toFixed(2).replace('.', ',');
      document.getElementById('p_stock').value = product.stock;
      document.getElementById('p_description').value = product.description || '';
      
      document.getElementById('productModal').style.display = 'flex';
    }

    function closeModal() {
      document.getElementById('productModal').style.display = 'none';
      document.getElementById('newCategoryWrapper').style.display = 'none';
      document.getElementById('p_new_category').required = false;
    }

    function toggleNewCategoryField() {
      const select = document.getElementById('p_category');
      const wrapper = document.getElementById('newCategoryWrapper');
      const input = document.getElementById('p_new_category');
      
      if (select.value === '__new__') {
        wrapper.style.display = 'block';
        input.required = true;
        input.focus();
      } else {
        wrapper.style.display = 'none';
        input.required = false;
        input.value = '';
      }
    }

    // Modal de Exclusão
    function confirmDelete(id, name) {
      document.getElementById('deleteProductId').value = id;
      document.getElementById('deleteTargetName').textContent = name;
      document.getElementById('deleteModal').style.display = 'flex';
    }

    function closeDeleteModal() {
      document.getElementById('deleteModal').style.display = 'none';
    }

    // AJAX para atualização rápida de estoque
    async function updateStock(id, change) {
      const stockElement = document.getElementById(`stock-val-${id}`);
      if (!stockElement) return;

      const formData = new FormData();
      formData.append('id', id);
      formData.append('change', change);

      try {
        const response = await fetch('index.php?action=update_stock', {
          method: 'POST',
          body: formData
        });

        if (response.ok) {
          const data = await response.json();
          if (data.status === 'success') {
            // Atualiza quantidade na lista
            stockElement.textContent = data.new_stock;
            
            // Atualiza cor de aviso para estoque baixo (<= 5)
            if (data.new_stock <= 5) {
              stockElement.classList.add('low');
            } else {
              stockElement.classList.remove('low');
            }

            // Atualiza os KPIs
            document.getElementById('kpi-total-prod').textContent = data.kpis.total_prod;
            document.getElementById('kpi-out-stock').textContent = data.kpis.out_stock;
            document.getElementById('kpi-low-stock').textContent = data.kpis.low_stock;
            document.getElementById('kpi-total-val').textContent = 'R$ ' + data.kpis.total_val;
          }
        }
      } catch (e) {
        console.error('Erro ao atualizar estoque:', e);
      }
    }

    // Filtro por categorias (Pills)
    function selectCategory(category, pillElement) {
      activeCategory = category;
      
      // Mudar classe ativa das pills
      document.querySelectorAll('.category-pills .pill').forEach(p => p.classList.remove('active'));
      pillElement.classList.add('active');

      filterProducts();
    }

    // Busca e Filtros Combinados
    function filterProducts() {
      const searchQuery = document.getElementById('searchInput').value.toLowerCase().trim();
      const rows = document.querySelectorAll('.product-row');

      rows.forEach(row => {
        const name = row.getAttribute('data-name');
        const category = row.getAttribute('data-category');

        const matchesSearch = name.includes(searchQuery);
        const matchesCategory = (activeCategory === 'todos' || category === activeCategory);

        if (matchesSearch && matchesCategory) {
          row.style.display = 'flex';
        } else {
          row.style.display = 'none';
        }
      });
    }

    // Os modais agora só fecham ao clicar no botão fechar (X) ou cancelar, evitando perda acidental de dados.
  </script>
</body>
</html>
