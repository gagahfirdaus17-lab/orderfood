<?php
session_start();
ini_set('display_errors', 1);
error_reporting(E_ALL);

// 1. Koneksi & auto-init database (XAMPP lokal)
$root = new PDO('mysql:host=127.0.0.1;charset=utf8mb4', 'root', '', [
  PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
]);
$root->exec('CREATE DATABASE IF NOT EXISTS food_order_db CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');

$pdo = new PDO('mysql:host=127.0.0.1;dbname=food_order_db;charset=utf8mb4', 'root', '', [
  PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
  PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);

$pdo->exec("
CREATE TABLE IF NOT EXISTS users (
  id INT AUTO_INCREMENT PRIMARY KEY,
  name VARCHAR(100) NOT NULL,
  email VARCHAR(120) NOT NULL UNIQUE,
  password VARCHAR(255) NOT NULL,
  role ENUM('user','admin') DEFAULT 'user',
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);
CREATE TABLE IF NOT EXISTS menus (
  id INT AUTO_INCREMENT PRIMARY KEY,
  name VARCHAR(120) NOT NULL,
  category VARCHAR(50) NOT NULL,
  price INT NOT NULL,
  description VARCHAR(255) DEFAULT '',
  image_url TEXT NOT NULL,
  is_available TINYINT(1) DEFAULT 1
);
CREATE TABLE IF NOT EXISTS orders (
  id INT AUTO_INCREMENT PRIMARY KEY,
  user_id INT NOT NULL,
  customer_name VARCHAR(100) NOT NULL,
  customer_phone VARCHAR(30) NOT NULL,
  address TEXT NOT NULL,
  payment_method VARCHAR(30) NOT NULL DEFAULT 'DANA',
  payment_account VARCHAR(100) DEFAULT NULL,
  payment_proof VARCHAR(255) DEFAULT NULL,
  total_price INT NOT NULL,
  status ENUM('Menunggu Konfirmasi','Diproses','Diantar','Selesai') DEFAULT 'Menunggu Konfirmasi',
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);
CREATE TABLE IF NOT EXISTS order_items (
  id INT AUTO_INCREMENT PRIMARY KEY,
  order_id INT NOT NULL,
  menu_id INT NOT NULL,
  variant_level VARCHAR(80) DEFAULT 'Normal',
  qty INT NOT NULL,
  price_at_order INT NOT NULL
);
");

$pdo->exec("ALTER TABLE orders MODIFY COLUMN payment_method VARCHAR(30) NOT NULL DEFAULT 'DANA'");
$pdo->exec("ALTER TABLE menus MODIFY COLUMN image_url TEXT NOT NULL");
$cols = $pdo->query("SHOW COLUMNS FROM orders LIKE 'payment_account'")->fetchAll();
if (!$cols) {
  $pdo->exec("ALTER TABLE orders ADD COLUMN payment_account VARCHAR(100) DEFAULT NULL AFTER payment_method");
}
$itemCols = $pdo->query("SHOW COLUMNS FROM order_items LIKE 'variant_level'")->fetchAll();
if (!$itemCols) {
  $pdo->exec("ALTER TABLE order_items ADD COLUMN variant_level VARCHAR(80) DEFAULT 'Normal' AFTER menu_id");
}

$uploadDir = __DIR__ . '/uploads';
if (!is_dir($uploadDir)) {
  @mkdir($uploadDir, 0777, true);
}

$imgDir = __DIR__ . '/assets/menu';
if (!is_dir($imgDir)) {
  @mkdir($imgDir, 0777, true);
}

// Cadangan SVG lokal bernuansa warm editorial kalau foto eksternal gagal dimuat / offline
function menuFallbackSvg(string $name, string $category): string {
  global $imgDir;
  $palettes = [
    'Makanan Berat' => ['#C84B31', '#E9B44C', 'MAKAN'],
    'Cemilan'        => ['#B4652A', '#F3D299', 'CEMILAN'],
    'Minuman'        => ['#2D6A6A', '#98C1C1', 'MINUM'],
    'Dessert'        => ['#9E476A', '#F2C6D4', 'DESSERT'],
  ];
  [$c1, $c2, $tag] = $palettes[$category] ?? ['#4A3F3A', '#C8B8AC', 'MENU'];

  $slug = preg_replace('/[^a-z0-9]+/i', '-', strtolower($name));
  $slug = trim($slug, '-') ?: 'menu';
  $file = $imgDir . '/' . $slug . '.svg';

  if (!is_file($file)) {
    $short = mb_strlen($name) > 26 ? mb_substr($name, 0, 25) . '...' : $name;
    $escName = htmlspecialchars($short, ENT_XML1);
    $escCat  = htmlspecialchars($category, ENT_XML1);
    $svg = '<?xml version="1.0" encoding="UTF-8"?>'
      . '<svg xmlns="http://www.w3.org/2000/svg" width="600" height="360" viewBox="0 0 600 360">'
      . '<defs><linearGradient id="bg" x1="0" y1="0" x2="1" y2="1">'
      . '<stop offset="0%" stop-color="' . $c1 . '"/><stop offset="100%" stop-color="' . $c2 . '"/>'
      . '</linearGradient></defs>'
      . '<rect width="600" height="360" fill="url(#bg)"/>'
      . '<rect x="235" y="75" width="130" height="34" rx="17" fill="#FAF6F0" fill-opacity="0.22"/>'
      . '<text x="300" y="98" text-anchor="middle" fill="#FAF6F0" font-family="Arial,sans-serif" font-size="14" font-weight="bold">' . $tag . '</text>'
      . '<text x="300" y="185" text-anchor="middle" fill="#FAF6F0" font-family="Arial,sans-serif" font-size="28" font-weight="bold">' . $escName . '</text>'
      . '<text x="300" y="225" text-anchor="middle" fill="#FAF6F0" fill-opacity="0.9" font-family="Arial,sans-serif" font-size="16">' . $escCat . '</text>'
      . '</svg>';
    file_put_contents($file, $svg);
  }
  return 'assets/menu/' . $slug . '.svg';
}

// Pilihan level otomatis sesuai menu & kategori
function levelOptionsForMenu(array $menu): array {
  $name = strtolower($menu['name'] ?? '');
  $desc = strtolower($menu['description'] ?? '');
  $cat  = $menu['category'] ?? '';

  $spicyKeywords = ['goreng', 'geprek', 'sate', 'bakso', 'penyet', 'sambal', 'pedas', 'kari', 'curry', 'lada hitam', 'wings', 'cireng', 'mentai', 'salsa', 'rawon', 'rendang'];
  $isSpicy = false;
  foreach ($spicyKeywords as $kw) {
    if (strpos($name, $kw) !== false || strpos($desc, $kw) !== false) {
      $isSpicy = true;
      break;
    }
  }

  if ($cat === 'Minuman') {
    return [
      'label'   => 'Level Gula & Es',
      'default' => 'Normal',
      'options' => ['Less Sugar', 'Normal', 'Extra Sweet', 'Less Ice', 'Extra Ice'],
    ];
  }

  if ($cat === 'Dessert') {
    return [
      'label'   => 'Level Manis & Topping',
      'default' => 'Normal',
      'options' => ['Less Sweet', 'Normal', 'Extra Sweet', 'Extra Topping'],
    ];
  }

  if ($isSpicy) {
    return [
      'label'   => 'Level Kepedasan',
      'default' => 'Level 1 (Sedikit Pedas)',
      'options' => [
        'Level 0 (Tidak Pedas)',
        'Level 1 (Sedikit Pedas)',
        'Level 2 (Pedas Sedang)',
        'Level 3 (Pedas)',
        'Level 4 (Sangat Pedas)',
        'Level 5 (Pedas Mampus)',
      ],
    ];
  }

  return [
    'label'   => 'Level Sajian',
    'default' => 'Original',
    'options' => ['Original', 'Extra Crispy', 'Extra Keju', 'Extra Saus'],
  ];
}

// Seed akun demo jika kosong
if ((int)$pdo->query('SELECT COUNT(*) FROM users')->fetchColumn() === 0) {
  $hash = password_hash('password', PASSWORD_DEFAULT);
  $stmt = $pdo->prepare('INSERT INTO users (name,email,password,role) VALUES (?,?,?,?)');
  $stmt->execute(['Admin Food', 'admin@food.com', $hash, 'admin']);
  $stmt->execute(['Gagah User', 'user@food.com', $hash, 'user']);
}

// 50 menu dengan foto makanan/minuman asli
$seedMenus = [
  ['Nasi Goreng Spesial','Makanan Berat',22000,'Nasi goreng kampung, telur, ayam suwir, kerupuk.','https://images.unsplash.com/photo-1603133872878-684f208fb84b?auto=format&fit=crop&w=600&q=80'],
  ['Mie Goreng Jawa','Makanan Berat',20000,'Mie tek-tek gurih manis dengan sayuran segar.','https://images.unsplash.com/photo-1612929633738-8fe44f7ec841?auto=format&fit=crop&w=600&q=80'],
  ['Ayam Geprek Sambal Bawang','Makanan Berat',18000,'Ayam crispy geprek dengan sambal bawang pedas.','https://images.unsplash.com/photo-1626082927389-6cd097cdc6ec?auto=format&fit=crop&w=600&q=80'],
  ['Sate Ayam Madura','Makanan Berat',25000,'10 tusuk sate ayam dengan bumbu kacang & lontong.','https://images.unsplash.com/photo-1555939594-58d7cb561ad1?auto=format&fit=crop&w=600&q=80'],
  ['Bakso Urat Komplit','Makanan Berat',19000,'Bakso urat sapi, tahu, mie kuning, kuah kaldu.','https://images.unsplash.com/photo-1569718212165-3a8278d5f624?auto=format&fit=crop&w=600&q=80'],
  ['Nasi Goreng Mawut','Makanan Berat',23000,'Campuran nasi goreng dan mie goreng bumbu rempah.','https://images.unsplash.com/photo-1512058564366-18510be2db19?auto=format&fit=crop&w=600&q=80'],
  ['Nasi Goreng Seafood','Makanan Berat',29000,'Nasi goreng udang, cumi, telur, dan sayuran.','https://images.unsplash.com/photo-1536304993881-ff6e9eefa2a6?auto=format&fit=crop&w=600&q=80'],
  ['Ayam Bakar Madu','Makanan Berat',26000,'Ayam bakar olesan madu & kecap, lalapan, sambal.','https://images.unsplash.com/photo-1598103442097-8b74394b95c6?auto=format&fit=crop&w=600&q=80'],
  ['Ayam Penyet Sambal Korek','Makanan Berat',21000,'Ayam goreng empuk penyet dengan sambal korek.','https://images.unsplash.com/photo-1604908176997-125f25cc6f3d?auto=format&fit=crop&w=600&q=80'],
  ['Rendang Sapi Padang','Makanan Berat',34000,'Daging sapi empuk dimasak santan & rempah Padang.','https://images.unsplash.com/photo-1544025162-d76694265947?auto=format&fit=crop&w=600&q=80'],
  ['Soto Ayam Lamongan','Makanan Berat',20000,'Kuah soto kuning gurih dengan koya & suwiran ayam.','https://images.unsplash.com/photo-1547592166-23ac45744acd?auto=format&fit=crop&w=600&q=80'],
  ['Rawon Daging Sapi','Makanan Berat',32000,'Sup daging hitam khas Jawa Timur dengan tauge.','https://images.unsplash.com/photo-1603105037880-880cd4edfb0d?auto=format&fit=crop&w=600&q=80'],
  ['Nasi Uduk Komplit','Makanan Berat',21000,'Nasi uduk harum, ayam goreng, orek, telur, sambal.','https://images.unsplash.com/photo-1516684732162-798a0062be99?auto=format&fit=crop&w=600&q=80'],
  ['Nasi Kuning Tumpeng Mini','Makanan Berat',24000,'Nasi kuning gurih dengan lauk lengkap & perkedel.','https://images.unsplash.com/photo-1596797038530-2c107229654b?auto=format&fit=crop&w=600&q=80'],
  ['Mie Ayam Bakso','Makanan Berat',18000,'Mie ayam kenyal dengan topping bakso & sawi.','https://images.unsplash.com/photo-1585032226651-759b368d7246?auto=format&fit=crop&w=600&q=80'],
  ['Kwetiau Goreng Sapi','Makanan Berat',24000,'Kwetiau pipih tumis irisan daging sapi & kecap.','https://images.unsplash.com/photo-1552611052-33e04de081de?auto=format&fit=crop&w=600&q=80'],
  ['Capcay Kuah Seafood','Makanan Berat',25000,'Sayuran segar & seafood dalam kuah kental gurih.','https://images.unsplash.com/photo-1563245372-f21724e3856d?auto=format&fit=crop&w=600&q=80'],
  ['Nasi Ayam Teriyaki','Makanan Berat',27000,'Potongan ayam saus teriyaki manis gurih & wijen.','https://images.unsplash.com/photo-1529042410759-befb1204b468?auto=format&fit=crop&w=600&q=80'],
  ['Nasi Katsu Curry','Makanan Berat',30000,'Chicken katsu renyah dengan saus kari Jepang hangat.','https://images.unsplash.com/photo-1604908176997-125f25cc6f3d?auto=format&fit=crop&w=600&q=80'],
  ['Spaghetti Bolognese','Makanan Berat',28000,'Pasta spaghetti dengan saus daging tomat & keju.','https://images.unsplash.com/photo-1621996346565-e3dbc646d9a9?auto=format&fit=crop&w=600&q=80'],
  ['Spaghetti Carbonara','Makanan Berat',29000,'Pasta creamy dengan keju parmesan & lada hitam.','https://images.unsplash.com/photo-1612874742237-6526221588e3?auto=format&fit=crop&w=600&q=80'],
  ['Nasi Kebuli Ayam','Makanan Berat',31000,'Nasi rempah Timur Tengah dengan ayam panggang.','https://images.unsplash.com/photo-1563379091339-03b21ab4a4f8?auto=format&fit=crop&w=600&q=80'],
  ['Gurame Bakar Kecap','Makanan Berat',45000,'Ikan gurame segar bakar bumbu kecap pedas manis.','https://images.unsplash.com/photo-1519708227418-c8fd9a32b7a2?auto=format&fit=crop&w=600&q=80'],
  ['Iga Bakar Lada Hitam','Makanan Berat',42000,'Iga sapi empuk panggang saus lada hitam.','https://images.unsplash.com/photo-1558030006-450675393462?auto=format&fit=crop&w=600&q=80'],
  ['Beef Burger Cheese','Cemilan',28000,'Patty sapi, keju cheddar leleh, selada, saus spesial.','https://images.unsplash.com/photo-1568901346375-23c9450c58cd?auto=format&fit=crop&w=600&q=80'],
  ['Kentang Goreng Crispy','Cemilan',14000,'Kentang goreng renyah dengan saus sambal & mayo.','https://images.unsplash.com/photo-1573080496219-bb080dd4f877?auto=format&fit=crop&w=600&q=80'],
  ['Tahu Walik Krispi','Cemilan',12000,'Tahu walik isi ayam gurih dengan sambal kecap.','https://images.unsplash.com/photo-1601050690597-df0568f70950?auto=format&fit=crop&w=600&q=80'],
  ['Cireng Isi Ayam Pedas','Cemilan',13000,'Cireng kenyal di dalam, renyah di luar, isian pedas.','https://images.unsplash.com/photo-1626700051175-6818013e1d4f?auto=format&fit=crop&w=600&q=80'],
  ['Dimsum Mentai (6 pcs)','Cemilan',23000,'Dimsum ayam hangat dengan saus mentai bakar.','https://images.unsplash.com/photo-1496116218417-1a781b1c416c?auto=format&fit=crop&w=600&q=80'],
  ['Chicken Wings BBQ (6 pcs)','Cemilan',26000,'Sayap ayam goreng balut saus BBQ smokey.','https://images.unsplash.com/photo-1527477396000-e27163b481c2?auto=format&fit=crop&w=600&q=80'],
  ['Risol Mayo Smoked Beef','Cemilan',15000,'Risol renyah isi smoked beef, telur, & mayo.','https://images.unsplash.com/photo-1541529086526-db283c563270?auto=format&fit=crop&w=600&q=80'],
  ['Pisang Goreng Keju Coklat','Cemilan',16000,'Pisang manis goreng topping keju & coklat parut.','https://images.unsplash.com/photo-1528207776546-365bb710ee93?auto=format&fit=crop&w=600&q=80'],
  ['Nachos Cheese Salsa','Cemilan',21000,'Keripik jagung renyah dengan saus keju & salsa.','https://images.unsplash.com/photo-1513456852971-30c0b8199d4d?auto=format&fit=crop&w=600&q=80'],
  ['Garlic Bread Mozzarella','Cemilan',17000,'Roti bawang panggang dengan lelehan mozzarella.','https://images.unsplash.com/photo-1619535860434-ba1d8fa12536?auto=format&fit=crop&w=600&q=80'],
  ['Es Teh Manis Jumbo','Minuman',6000,'Teh wangi pilihan dengan es batu segar.','https://images.unsplash.com/photo-1556679343-c7306c1976bc?auto=format&fit=crop&w=600&q=80'],
  ['Es Kopi Susu Gula Aren','Minuman',16000,'Espresso, susu creamy, dan gula aren asli.','https://images.unsplash.com/photo-1461023058943-07fcbe16d735?auto=format&fit=crop&w=600&q=80'],
  ['Jus Alpukat Coklat','Minuman',15000,'Alpukat mentega kental dengan topping coklat.','https://images.unsplash.com/photo-1623065422902-30a2d299bbe4?auto=format&fit=crop&w=600&q=80'],
  ['Es Jeruk Peras Segar','Minuman',10000,'Jeruk peras asli tanpa pemanis buatan berlebih.','https://images.unsplash.com/photo-1613478223719-2ab802602423?auto=format&fit=crop&w=600&q=80'],
  ['Matcha Latte Ice','Minuman',18000,'Bubuk matcha premium dipadukan susu dingin.','https://images.unsplash.com/photo-1515823064-d6e0c04616a7?auto=format&fit=crop&w=600&q=80'],
  ['Thai Tea Original','Minuman',14000,'Teh Thailand kental manis dengan susu evaporasi.','https://images.unsplash.com/photo-1558857563-b371033873b8?auto=format&fit=crop&w=600&q=80'],
  ['Lemon Tea Sparkling','Minuman',13000,'Teh lemon dingin segar dengan sensasi soda.','https://images.unsplash.com/photo-1513558161293-cdaf765ed2fd?auto=format&fit=crop&w=600&q=80'],
  ['Coklat Klasik Dingin','Minuman',15000,'Minuman coklat pekat dengan es batu.','https://images.unsplash.com/photo-1542990253-0d0f5be5f0ed?auto=format&fit=crop&w=600&q=80'],
  ['Jus Mangga Harum Manis','Minuman',14000,'Jus mangga segar kental dan manis alami.','https://images.unsplash.com/photo-1546173159-315724a31696?auto=format&fit=crop&w=600&q=80'],
  ['Es Campur Spesial','Minuman',17000,'Cincau, kolang-kaling, alpukat, sirup, susu.','https://images.unsplash.com/photo-1563805042-7684c019e1cb?auto=format&fit=crop&w=600&q=80'],
  ['Brown Sugar Boba Milk','Minuman',19000,'Susu segar dengan boba kenyal & gula merah.','https://images.unsplash.com/photo-1572490122747-3968b75cc699?auto=format&fit=crop&w=600&q=80'],
  ['Americano Ice','Minuman',15000,'Kopi hitam espresso dingin yang menyegarkan.','https://images.unsplash.com/photo-1517701604599-bb29b565090c?auto=format&fit=crop&w=600&q=80'],
  ['Choco Lava Cake','Dessert',22000,'Kue coklat hangat dengan lelehan di tengah.','https://images.unsplash.com/photo-1624353365286-3f8d62daad51?auto=format&fit=crop&w=600&q=80'],
  ['Cheesecake Strawberry','Dessert',24000,'Potongan cheesecake lembut dengan selai stroberi.','https://images.unsplash.com/photo-1533134242443-d4fd215305ad?auto=format&fit=crop&w=600&q=80'],
  ['Puding Regal Coklat','Dessert',15000,'Puding susu & coklat dengan lapisan biskuit regal.','https://images.unsplash.com/photo-1488477181946-6428a0291777?auto=format&fit=crop&w=600&q=80'],
  ['Donat Glaze Mix (3 pcs)','Dessert',18000,'Donat empuk dengan glaze coklat, tiramisu, stroberi.','https://images.unsplash.com/photo-1551024601-bec78aea704b?auto=format&fit=crop&w=600&q=80'],
];

$existingMenus = $pdo->query('SELECT id, name, image_url FROM menus')->fetchAll();
$byName = [];
foreach ($existingMenus as $em) {
  $byName[strtolower($em['name'])] = $em;
}

$insMenu = $pdo->prepare('INSERT INTO menus (name,category,price,description,image_url) VALUES (?,?,?,?,?)');
$updImg  = $pdo->prepare('UPDATE menus SET image_url=? WHERE id=?');

foreach ($seedMenus as [$mName, $mCat, $mPrice, $mDesc, $imgUrl]) {
  menuFallbackSvg($mName, $mCat);
  $key = strtolower($mName);
  if (!isset($byName[$key])) {
    $insMenu->execute([$mName, $mCat, $mPrice, $mDesc, $imgUrl]);
  } elseif (
    in_array($key, ['garlic bread mozzarella', 'nasi katsu curry'], true) ||
    strpos($byName[$key]['image_url'], 'assets/menu/') === 0 ||
    $byName[$key]['image_url'] === ''
  ) {
    $updImg->execute([$imgUrl, $byName[$key]['id']]);
  }
}

function rp($n): string {
  return 'Rp ' . number_format((int)$n, 0, ',', '.');
}
function cartQty(): int {
  $sum = 0;
  foreach (($_SESSION['cart'] ?? []) as $row) {
    $sum += (int)($row['qty'] ?? 0);
  }
  return $sum;
}

$paymentAccounts = [
  'DANA' => [
    'label' => 'Transfer DANA',
    'account' => '085728523202',
    'holder' => 'GAGAH RIADIL FIRDAUS',
  ],
];

$msg = $_SESSION['flash_msg'] ?? '';
$err = $_SESSION['flash_err'] ?? '';
$activeTab = $_SESSION['auth_tab'] ?? 'login';
unset($_SESSION['flash_msg'], $_SESSION['flash_err'], $_SESSION['auth_tab']);

$page = $_GET['page'] ?? 'menu';

if ($page === 'logout') {
  session_unset();
  session_destroy();
  header('Location: index.php');
  exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  $act = $_POST['act'] ?? '';

  if ($act === 'register') {
    $name = trim($_POST['name'] ?? '');
    $email = strtolower(trim($_POST['email'] ?? ''));
    $pass = $_POST['password'] ?? '';
    $_SESSION['auth_tab'] = 'register';

    if ($name === '' || $email === '' || $pass === '') {
      $_SESSION['flash_err'] = 'Nama, email, dan password wajib diisi.';
    } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
      $_SESSION['flash_err'] = 'Format email tidak valid.';
    } elseif (strlen($pass) < 6) {
      $_SESSION['flash_err'] = 'Password minimal 6 karakter.';
    } else {
      $cek = $pdo->prepare('SELECT id FROM users WHERE LOWER(email) = ?');
      $cek->execute([$email]);
      if ($cek->fetch()) {
        $_SESSION['flash_err'] = 'Email sudah terdaftar. Silakan login atau pakai email lain.';
      } else {
        $stmt = $pdo->prepare('INSERT INTO users (name,email,password,role) VALUES (?,?,?,?)');
        $stmt->execute([$name, $email, password_hash($pass, PASSWORD_DEFAULT), 'user']);
        $_SESSION['flash_msg'] = 'Akun berhasil dibuat! Silakan login.';
        $_SESSION['auth_tab'] = 'login';
      }
    }
    header('Location: index.php');
    exit;
  }

  if ($act === 'login') {
    $email = strtolower(trim($_POST['email'] ?? ''));
    $pass = $_POST['password'] ?? '';
    $_SESSION['auth_tab'] = 'login';

    $stmt = $pdo->prepare('SELECT * FROM users WHERE LOWER(email) = ?');
    $stmt->execute([$email]);
    $u = $stmt->fetch();
    if ($u && password_verify($pass, $u['password'])) {
      session_regenerate_id(true);
      $_SESSION['user'] = [
        'id' => $u['id'],
        'name' => $u['name'],
        'email' => $u['email'],
        'role' => $u['role'],
      ];
      header('Location: index.php?page=menu');
      exit;
    }
    $_SESSION['flash_err'] = 'Email atau password salah.';
    header('Location: index.php');
    exit;
  }

  if (!empty($_SESSION['user'])) {
    if ($act === 'add_cart') {
      $id = (int)($_POST['menu_id'] ?? 0);
      if ($id > 0) {
        $stM = $pdo->prepare('SELECT * FROM menus WHERE id=?');
        $stM->execute([$id]);
        $menuRow = $stM->fetch();
        $cfg = $menuRow ? levelOptionsForMenu($menuRow) : ['default' => 'Normal', 'options' => ['Normal']];
        $lvl = trim($_POST['variant_level'] ?? $cfg['default']);
        if (!in_array($lvl, $cfg['options'], true)) {
          $lvl = $cfg['default'];
        }
        $key = $id . '|' . $lvl;
        if (!isset($_SESSION['cart'][$key])) {
          $_SESSION['cart'][$key] = ['menu_id' => $id, 'level' => $lvl, 'qty' => 0];
        }
        $_SESSION['cart'][$key]['qty'] += 1;
      }
      header('Location: index.php?page=menu&added=1');
      exit;
    }

    if ($act === 'qty') {
      $key = (string)($_POST['cart_key'] ?? '');
      $delta = (int)($_POST['delta'] ?? 0);
      if ($key !== '' && isset($_SESSION['cart'][$key])) {
        $_SESSION['cart'][$key]['qty'] += $delta;
        if ($_SESSION['cart'][$key]['qty'] <= 0) {
          unset($_SESSION['cart'][$key]);
        }
      }
      header('Location: index.php?page=checkout');
      exit;
    }

    if ($act === 'checkout') {
      $cart = $_SESSION['cart'] ?? [];
      if ($cart) {
        $ids = array_unique(array_map(fn($r) => (int)$r['menu_id'], $cart));
        $ph = implode(',', array_fill(0, count($ids), '?'));
        $st = $pdo->prepare("SELECT * FROM menus WHERE id IN ($ph)");
        $st->execute($ids);
        $menuMap = [];
        foreach ($st->fetchAll() as $m) {
          $menuMap[(int)$m['id']] = $m;
        }

        $total = 0;
        $orderLines = [];
        foreach ($cart as $row) {
          $mid = (int)$row['menu_id'];
          $q = (int)$row['qty'];
          if (!isset($menuMap[$mid]) || $q <= 0) continue;
          $price = (int)$menuMap[$mid]['price'];
          $total += $price * $q;
          $orderLines[] = [
            'menu_id' => $mid,
            'level' => (string)($row['level'] ?? 'Normal'),
            'qty' => $q,
            'price' => $price,
          ];
        }

        if ($orderLines) {
          $proof = null;
          if (!empty($_FILES['proof']['name']) && is_uploaded_file($_FILES['proof']['tmp_name'])) {
            $ext = strtolower(pathinfo($_FILES['proof']['name'], PATHINFO_EXTENSION));
            if (in_array($ext, ['jpg', 'jpeg', 'png', 'webp'], true)) {
              $proof = 'bukti_' . time() . '_' . random_int(100, 999) . '.' . $ext;
              move_uploaded_file($_FILES['proof']['tmp_name'], $uploadDir . '/' . $proof);
            }
          }

          $method = 'DANA';
          $account = $paymentAccounts[$method]['account'];

          $pdo->beginTransaction();
          $pdo->prepare('INSERT INTO orders (user_id,customer_name,customer_phone,address,payment_method,payment_account,payment_proof,total_price) VALUES (?,?,?,?,?,?,?,?)')
              ->execute([
                $_SESSION['user']['id'],
                trim($_POST['customer_name'] ?? ''),
                trim($_POST['customer_phone'] ?? ''),
                trim($_POST['address'] ?? ''),
                $method,
                $account,
                $proof,
                $total,
              ]);
          $oid = (int)$pdo->lastInsertId();
          $insItem = $pdo->prepare('INSERT INTO order_items (order_id,menu_id,variant_level,qty,price_at_order) VALUES (?,?,?,?,?)');
          foreach ($orderLines as $line) {
            $insItem->execute([$oid, $line['menu_id'], $line['level'], $line['qty'], $line['price']]);
          }
          $pdo->commit();
          unset($_SESSION['cart']);
          header('Location: index.php?page=orders&ok=' . $oid);
          exit;
        }
      }
    }

    if ($act === 'admin_status' && $_SESSION['user']['role'] === 'admin') {
      $stVal = $_POST['status'] ?? 'Menunggu Konfirmasi';
      if (in_array($stVal, ['Menunggu Konfirmasi', 'Diproses', 'Diantar', 'Selesai'], true)) {
        $pdo->prepare('UPDATE orders SET status=? WHERE id=?')->execute([$stVal, (int)($_POST['order_id'] ?? 0)]);
      }
      header('Location: index.php?page=admin');
      exit;
    }

    if ($act === 'admin_menu' && $_SESSION['user']['role'] === 'admin') {
      $mName = trim($_POST['name'] ?? '');
      $mCat  = trim($_POST['category'] ?? '');
      $imgUrl = trim($_POST['image_url'] ?? '');
      if ($imgUrl === '') {
        $imgUrl = menuFallbackSvg($mName, $mCat);
      }
      $pdo->prepare('INSERT INTO menus (name,category,price,description,image_url) VALUES (?,?,?,?,?)')
          ->execute([$mName, $mCat, (int)($_POST['price'] ?? 0), trim($_POST['description'] ?? ''), $imgUrl]);
      header('Location: index.php?page=admin');
      exit;
    }
  }
}

$user = $_SESSION['user'] ?? null;
$total = 0;
?>
<!doctype html>
<html lang="id">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>FoodOrder</title>
  <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
  <style>
    :root{
      --bg:#FAF6F0;
      --surface:#FFFFFF;
      --ink:#2D2420;
      --muted:#7A6A62;
      --accent:#C84B31;
      --accent-dark:#A63A23;
      --gold:#E9B44C;
      --border:#ECE3D8;
    }
    body{color:var(--ink);letter-spacing:-0.01em}
    .app-bg{background:radial-gradient(circle at top right,#F6EAD9 0%,var(--bg) 55%);min-height:100vh}
    .auth-bg{min-height:100vh;background:linear-gradient(145deg,#2D2420 0%,#5C3A2E 48%,#C84B31 100%);display:flex;align-items:center;justify-content:center}
    .nav-aesthetic{background:rgba(45,36,32,0.94);backdrop-filter:blur(10px);border-bottom:1px solid rgba(233,180,76,0.22)}
    .card{background:var(--surface);border:1px solid var(--border)!important;border-radius:1rem;transition:transform .2s ease,box-shadow .2s ease}
    .menu-card:hover{transform:translateY(-4px);box-shadow:0 14px 30px rgba(45,36,32,0.1)!important}
    .menu-img{height:186px;width:100%;object-fit:cover;display:block;border-top-left-radius:1rem;border-top-right-radius:1rem}
    .text-accent{color:var(--accent)!important}
    .text-muted{color:var(--muted)!important}
    .badge-cat{background:#F7E5C4!important;color:#5A3810!important;font-weight:600;border-radius:999px;padding:.35rem .7rem}
    .btn-accent{background:var(--accent);border-color:var(--accent);color:#FAF6F0}
    .btn-accent:hover,.btn-accent:focus{background:var(--accent-dark);border-color:var(--accent-dark);color:#FAF6F0}
    .btn-outline-accent{border-color:var(--accent);color:var(--accent);background:transparent}
    .btn-outline-accent:hover{background:var(--accent);color:#FAF6F0}
    .nav-pills .nav-link{color:var(--muted);border-radius:.75rem}
    .nav-pills .nav-link.active{background:var(--accent)!important;color:#FAF6F0!important}
    .form-control,.form-select{border-color:var(--border);border-radius:.7rem;background:#FCF9F5}
    .form-control:focus,.form-select:focus{border-color:var(--accent);box-shadow:0 0 0 .2rem rgba(200,75,49,.16);background:#fff}
    code{color:var(--accent-dark);background:#F9EFE6;padding:.15rem .4rem;border-radius:.35rem}
  </style>
</head>
<body class="<?= $user ? 'app-bg' : 'auth-bg p-3' ?>">

<?php if (!$user): ?>
  <div class="card shadow-lg p-4" style="max-width:420px;width:100%;border-radius:1.35rem">
    <h3 class="fw-bold text-center text-accent mb-1">FoodOrder</h3>
    <p class="text-center text-muted small">Kurasi rasa hangat — masuk atau daftar untuk memesan</p>
    <?php if ($err): ?><div class="alert alert-danger py-2"><?= htmlspecialchars($err) ?></div><?php endif; ?>
    <?php if ($msg): ?><div class="alert alert-success py-2"><?= htmlspecialchars($msg) ?></div><?php endif; ?>

    <ul class="nav nav-pills nav-fill mb-3">
      <li class="nav-item">
        <button type="button" class="nav-link <?= $activeTab === 'login' ? 'active' : '' ?>" data-bs-toggle="pill" data-bs-target="#tab-login">Login</button>
      </li>
      <li class="nav-item">
        <button type="button" class="nav-link <?= $activeTab === 'register' ? 'active' : '' ?>" data-bs-toggle="pill" data-bs-target="#tab-register">Daftar</button>
      </li>
    </ul>

    <div class="tab-content">
      <div class="tab-pane fade <?= $activeTab === 'login' ? 'show active' : '' ?>" id="tab-login">
        <form method="post" autocomplete="off">
          <input type="hidden" name="act" value="login">
          <input type="email" name="email" class="form-control mb-2" placeholder="Email" required>
          <input type="password" name="password" class="form-control mb-3" placeholder="Password" required>
          <button class="btn btn-accent w-100 fw-bold py-2">Masuk</button>
        </form>
      </div>

      <div class="tab-pane fade <?= $activeTab === 'register' ? 'show active' : '' ?>" id="tab-register">
        <form method="post" autocomplete="off">
          <input type="hidden" name="act" value="register">
          <input type="text" name="name" class="form-control mb-2" placeholder="Nama Lengkap" required>
          <input type="email" name="email" class="form-control mb-2" placeholder="Email" required>
          <input type="password" name="password" class="form-control mb-3" placeholder="Password (min 6)" minlength="6" required>
          <button class="btn btn-dark w-100 fw-bold py-2">Daftar</button>
        </form>
      </div>
    </div>
  </div>
<?php else: ?>
  <nav class="navbar navbar-dark nav-aesthetic sticky-top shadow-sm">
    <div class="container">
      <a class="navbar-brand fw-bold" href="?page=menu">FoodOrder <span style="color:var(--gold)">●</span></a>
      <div class="d-flex flex-wrap gap-2">
        <a href="?page=menu" class="btn btn-outline-light btn-sm rounded-pill px-3">Menu</a>
        <a href="?page=checkout" class="btn btn-accent btn-sm fw-bold rounded-pill px-3">Keranjang (<?= cartQty() ?>)</a>
        <a href="?page=orders" class="btn btn-outline-light btn-sm rounded-pill px-3">Pesanan</a>
        <?php if ($user['role'] === 'admin'): ?><a href="?page=admin" class="btn btn-warning btn-sm fw-bold rounded-pill px-3">Admin</a><?php endif; ?>
        <a href="?page=logout" class="btn btn-outline-secondary btn-sm text-light rounded-pill px-3">Keluar</a>
      </div>
    </div>
  </nav>

  <div class="container py-4">
    <?php if ($page === 'menu'):
      $q = trim($_GET['q'] ?? '');
      $cat = $_GET['cat'] ?? '';
      $sql = 'SELECT * FROM menus WHERE is_available=1';
      $p = [];
      if ($cat) { $sql .= ' AND category=?'; $p[] = $cat; }
      if ($q) { $sql .= ' AND (name LIKE ? OR description LIKE ?)'; $p[] = "%$q%"; $p[] = "%$q%"; }
      $sql .= ' ORDER BY id ASC';
      $st = $pdo->prepare($sql);
      $st->execute($p);
      $menus = $st->fetchAll();
      $cats = $pdo->query('SELECT DISTINCT category FROM menus ORDER BY category')->fetchAll(PDO::FETCH_COLUMN);
    ?>
      <?php if (!empty($_GET['added'])): ?><div class="alert alert-success py-2 rounded-3">Ditambahkan ke keranjang! <a href="?page=checkout" class="fw-bold">Checkout</a></div><?php endif; ?>
      <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-4">
        <div class="d-flex gap-2 flex-wrap">
          <a href="?page=menu" class="btn btn-sm rounded-pill px-3 <?= $cat === '' ? 'btn-accent' : 'btn-outline-accent' ?>">Semua (<?= count($menus) ?>)</a>
          <?php foreach ($cats as $c): ?>
            <a href="?page=menu&cat=<?= urlencode($c) ?>" class="btn btn-sm rounded-pill px-3 <?= $cat === $c ? 'btn-accent' : 'btn-outline-accent' ?>"><?= htmlspecialchars($c) ?></a>
          <?php endforeach; ?>
        </div>
        <form class="d-flex gap-2">
          <input type="hidden" name="page" value="menu">
          <input name="q" value="<?= htmlspecialchars($q) ?>" class="form-control form-control-sm" placeholder="Cari menu...">
          <button class="btn btn-accent btn-sm px-3 rounded-pill">Cari</button>
        </form>
      </div>
      <div class="row g-4">
        <?php foreach ($menus as $m):
          $fallback = menuFallbackSvg($m['name'], $m['category']);
          $src = $m['image_url'] ?: $fallback;
          $lvlCfg = levelOptionsForMenu($m);
        ?>
          <div class="col-12 col-sm-6 col-lg-4">
            <div class="card menu-card h-100 shadow-sm">
              <img src="<?= htmlspecialchars($src) ?>" data-fallback="<?= htmlspecialchars($fallback) ?>" onerror="if(this.dataset.fallback && this.src!==this.dataset.fallback){this.src=this.dataset.fallback;}" class="menu-img" alt="<?= htmlspecialchars($m['name']) ?>">
              <div class="card-body d-flex flex-column">
                <span class="badge badge-cat align-self-start mb-2"><?= htmlspecialchars($m['category']) ?></span>
                <h6 class="fw-bold mb-1"><?= htmlspecialchars($m['name']) ?></h6>
                <p class="text-muted small flex-grow-1"><?= htmlspecialchars($m['description']) ?></p>
                <form method="post" class="mt-2">
                  <input type="hidden" name="act" value="add_cart">
                  <input type="hidden" name="menu_id" value="<?= (int)$m['id'] ?>">
                  <label class="form-label small text-muted mb-1"><?= htmlspecialchars($lvlCfg['label']) ?></label>
                  <select name="variant_level" class="form-select form-select-sm mb-2">
                    <?php foreach ($lvlCfg['options'] as $opt): ?>
                      <option value="<?= htmlspecialchars($opt) ?>" <?= $opt === $lvlCfg['default'] ? 'selected' : '' ?>><?= htmlspecialchars($opt) ?></option>
                    <?php endforeach; ?>
                  </select>
                  <div class="d-flex justify-content-between align-items-center pt-1">
                    <span class="fw-bold text-accent"><?= rp($m['price']) ?></span>
                    <button class="btn btn-accent btn-sm rounded-pill px-3">+ Tambah</button>
                  </div>
                </form>
              </div>
            </div>
          </div>
        <?php endforeach; ?>
      </div>

    <?php elseif ($page === 'checkout'):
      $cart = $_SESSION['cart'] ?? [];
      $items = [];
      if ($cart) {
        $ids = array_unique(array_map(fn($r) => (int)$r['menu_id'], $cart));
        $ph = implode(',', array_fill(0, count($ids), '?'));
        $st = $pdo->prepare("SELECT * FROM menus WHERE id IN ($ph)");
        $st->execute($ids);
        $menuMap = [];
        foreach ($st->fetchAll() as $m) {
          $menuMap[(int)$m['id']] = $m;
        }
        foreach ($cart as $key => $row) {
          $mid = (int)$row['menu_id'];
          if (!isset($menuMap[$mid])) continue;
          $m = $menuMap[$mid];
          $q = (int)$row['qty'];
          $sub = (int)$m['price'] * $q;
          $total += $sub;
          $items[] = ['key' => $key, 'm' => $m, 'level' => (string)($row['level'] ?? 'Normal'), 'q' => $q, 'sub' => $sub];
        }
      }
      $dana = $paymentAccounts['DANA'];
    ?>
      <h4 class="fw-bold mb-3">Checkout</h4>
      <?php if (!$items): ?>
        <div class="alert alert-light border">Keranjang kosong. <a href="?page=menu" class="text-accent fw-bold">Pilih menu</a></div>
      <?php else: ?>
        <div class="row g-4">
          <div class="col-lg-6">
            <div class="card p-3 shadow-sm">
              <?php foreach ($items as $it): ?>
                <div class="d-flex justify-content-between align-items-center border-bottom py-2" style="border-color:var(--border)!important">
                  <div>
                    <strong><?= htmlspecialchars($it['m']['name']) ?></strong><br>
                    <span class="badge badge-cat mt-1"><?= htmlspecialchars($it['level']) ?></span>
                    <small class="text-muted ms-1"><?= rp($it['m']['price']) ?></small>
                  </div>
                  <form method="post" class="d-flex gap-1 align-items-center">
                    <input type="hidden" name="act" value="qty">
                    <input type="hidden" name="cart_key" value="<?= htmlspecialchars($it['key']) ?>">
                    <button name="delta" value="-1" class="btn btn-sm btn-outline-secondary rounded-circle" style="width:30px;height:30px;padding:0">-</button>
                    <span class="px-2 fw-bold"><?= $it['q'] ?></span>
                    <button name="delta" value="1" class="btn btn-sm btn-outline-secondary rounded-circle" style="width:30px;height:30px;padding:0">+</button>
                  </form>
                  <strong class="text-accent"><?= rp($it['sub']) ?></strong>
                </div>
              <?php endforeach; ?>
              <div class="d-flex justify-content-between pt-3 fs-5 fw-bold">
                <span>Total</span><span class="text-accent"><?= rp($total) ?></span>
              </div>
            </div>
          </div>
          <div class="col-lg-6">
            <form method="post" enctype="multipart/form-data" class="card p-4 shadow-sm">
              <input type="hidden" name="act" value="checkout">
              <input type="hidden" name="payment_method" value="DANA">
              <input name="customer_name" class="form-control mb-2" value="<?= htmlspecialchars($user['name']) ?>" required>
              <input name="customer_phone" class="form-control mb-2" placeholder="No. HP / WA" required>
              <textarea name="address" class="form-control mb-3" placeholder="Alamat pengiriman" required></textarea>

              <div class="p-3 rounded mb-3" style="background:#FAF6F0;border:1px solid var(--border)">
                <div class="d-flex justify-content-between align-items-start gap-2">
                  <div>
                    <div class="fw-bold text-accent"><?= htmlspecialchars($dana['label']) ?></div>
                    <div class="small text-muted">Atas nama: <strong><?= htmlspecialchars($dana['holder']) ?></strong></div>
                    <div class="mt-1">No. DANA: <code id="danaNumber" class="fs-6"><?= htmlspecialchars($dana['account']) ?></code></div>
                  </div>
                  <button type="button" class="btn btn-outline-accent btn-sm rounded-pill px-3" id="copyBtn" onclick="copyDana()">Salin</button>
                </div>
                <div class="text-center mt-3">
                  <img src="https://api.qrserver.com/v1/create-qr-code/?size=170x170&data=<?= urlencode('DANA|' . $dana['account'] . '|' . $dana['holder'] . '|' . $total) ?>" alt="QR DANA" class="rounded">
                  <div class="small mt-2">Total Bayar: <strong><?= rp($total) ?></strong></div>
                </div>
              </div>

              <label class="form-label small text-muted">Upload Bukti Transfer DANA</label>
              <input type="file" name="proof" class="form-control mb-3" accept="image/*">
              <button class="btn btn-accent w-100 fw-bold py-2 rounded-pill">Buat Pesanan</button>
            </form>
          </div>
        </div>
      <?php endif; ?>

    <?php elseif ($page === 'orders'):
      $st = $pdo->prepare('SELECT * FROM orders WHERE user_id=? ORDER BY id DESC');
      $st->execute([$user['id']]);
      $orders = $st->fetchAll();
      $itemStmt = $pdo->prepare('SELECT oi.*, m.name FROM order_items oi JOIN menus m ON m.id=oi.menu_id WHERE oi.order_id=?');
    ?>
      <div class="d-flex justify-content-between mb-3">
        <h4 class="fw-bold">Riwayat Pesanan</h4>
        <button onclick="window.print()" class="btn btn-dark btn-sm rounded-pill px-3">Cetak</button>
      </div>
      <?php if (!empty($_GET['ok'])): ?><div class="alert alert-success rounded-3">Pesanan #<?= (int)$_GET['ok'] ?> berhasil dibuat!</div><?php endif; ?>
      <?php foreach ($orders as $o):
        $itemStmt->execute([(int)$o['id']]);
        $oItems = $itemStmt->fetchAll();
      ?>
        <div class="card p-3 mb-2 shadow-sm">
          <div class="d-flex justify-content-between">
            <strong>#<?= (int)$o['id'] ?> — <?= htmlspecialchars($o['payment_method']) ?></strong>
            <span class="badge badge-cat"><?= htmlspecialchars($o['status']) ?></span>
          </div>
          <?php if ($oItems): ?>
            <ul class="small mb-1 mt-2 ps-3">
              <?php foreach ($oItems as $oi): ?>
                <li><?= htmlspecialchars($oi['name']) ?> (<strong><?= htmlspecialchars($oi['variant_level'] ?: 'Normal') ?></strong>) x<?= (int)$oi['qty'] ?></li>
              <?php endforeach; ?>
            </ul>
          <?php endif; ?>
          <div class="small mt-1">Tujuan: <code><?= htmlspecialchars($o['payment_account'] ?? '085728523202') ?></code> (GAGAH RIADIL FIRDAUS)</div>
          <small class="text-muted"><?= htmlspecialchars($o['address']) ?></small>
          <div class="fw-bold text-accent mt-1"><?= rp($o['total_price']) ?></div>
        </div>
      <?php endforeach; ?>

    <?php elseif ($page === 'admin' && $user['role'] === 'admin'):
      $orders = $pdo->query('SELECT * FROM orders ORDER BY id DESC')->fetchAll();
      $itemStmt = $pdo->prepare('SELECT oi.*, m.name FROM order_items oi JOIN menus m ON m.id=oi.menu_id WHERE oi.order_id=?');
    ?>
      <h4 class="fw-bold mb-3">Admin Panel</h4>
      <form method="post" class="card p-3 shadow-sm mb-4">
        <input type="hidden" name="act" value="admin_menu">
        <div class="row g-2">
          <div class="col-md-3"><input name="name" class="form-control" placeholder="Nama menu" required></div>
          <div class="col-md-2"><input name="category" class="form-control" placeholder="Kategori" required></div>
          <div class="col-md-2"><input name="price" type="number" class="form-control" placeholder="Harga" required></div>
          <div class="col-md-5"><input name="image_url" class="form-control" placeholder="URL Gambar (kosongkan untuk otomatis)"></div>
          <div class="col-md-10"><input name="description" class="form-control" placeholder="Deskripsi"></div>
          <div class="col-md-2"><button class="btn btn-accent w-100 rounded-pill">+ Menu</button></div>
        </div>
      </form>
      <div class="card p-2 shadow-sm table-responsive">
        <table class="table table-sm align-middle mb-0">
          <thead><tr><th>#</th><th>Pemesan</th><th>Detail Item</th><th>Bayar</th><th>Total</th><th>Bukti</th><th>Status</th></tr></thead>
          <tbody>
            <?php foreach ($orders as $o):
              $itemStmt->execute([(int)$o['id']]);
              $oItems = $itemStmt->fetchAll();
            ?>
              <tr>
                <td><?= (int)$o['id'] ?></td>
                <td><?= htmlspecialchars($o['customer_name']) ?></td>
                <td class="small">
                  <?php foreach ($oItems as $oi): ?>
                    <div><?= htmlspecialchars($oi['name']) ?> — <code><?= htmlspecialchars($oi['variant_level'] ?: 'Normal') ?></code> x<?= (int)$oi['qty'] ?></div>
                  <?php endforeach; ?>
                </td>
                <td><?= htmlspecialchars($o['payment_method']) ?><br><small><code><?= htmlspecialchars($o['payment_account'] ?? '085728523202') ?></code></small></td>
                <td><?= rp($o['total_price']) ?></td>
                <td><?= $o['payment_proof'] ? '<a href="uploads/' . htmlspecialchars($o['payment_proof']) . '" target="_blank">Lihat</a>' : '-' ?></td>
                <td>
                  <form method="post" class="d-flex gap-1">
                    <input type="hidden" name="act" value="admin_status">
                    <input type="hidden" name="order_id" value="<?= (int)$o['id'] ?>">
                    <select name="status" class="form-select form-select-sm">
                      <?php foreach (['Menunggu Konfirmasi','Diproses','Diantar','Selesai'] as $s): ?>
                        <option <?= $o['status'] === $s ? 'selected' : '' ?>><?= $s ?></option>
                      <?php endforeach; ?>
                    </select>
                    <button class="btn btn-accent btn-sm rounded-pill px-3">OK</button>
                  </form>
                </td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    <?php endif; ?>
  </div>
<?php endif; ?>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
<script>
function copyDana() {
  const el = document.getElementById('danaNumber');
  const btn = document.getElementById('copyBtn');
  if (!el) return;
  navigator.clipboard?.writeText(el.textContent.trim());
  if (btn) {
    const old = btn.textContent;
    btn.textContent = 'Tersalin';
    setTimeout(() => btn.textContent = old, 1200);
  }
}
</script>
</body>
</html>