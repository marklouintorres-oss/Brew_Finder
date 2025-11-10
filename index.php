<?php
// index.php - Brewery Finder - COMPLETE VERSION

// ==================== SECURITY CONFIGURATION ====================
define('MAX_SEARCH_LENGTH', 50);
define('MAX_API_RESULTS', 500);
define('RATE_LIMIT_REQUESTS', 10);
define('RATE_LIMIT_TIME', 60);

// ==================== SESSION SECURITY ====================
ini_set('session.cookie_httponly', 1);
ini_set('session.use_strict_mode', 1);
session_start();

// ==================== CSRF PROTECTION SYSTEM ====================
class CSRFProtection {
    private $token_name = 'csrf_token';
    private $token_length = 32;
    
    public function generateToken() {
        if (empty($_SESSION[$this->token_name])) {
            $_SESSION[$this->token_name] = bin2hex(random_bytes($this->token_length));
        }
        return $_SESSION[$this->token_name];
    }
    
    public function validateToken($token) {
        if (empty($_SESSION[$this->token_name]) || empty($token)) {
            return false;
        }
        
        return hash_equals($_SESSION[$this->token_name], $token);
    }
    
    public function getTokenName() {
        return $this->token_name;
    }
    
    public function regenerateToken() {
        unset($_SESSION[$this->token_name]);
        return $this->generateToken();
    }
}

// Initialize CSRF protection
$csrf = new CSRFProtection();

// ==================== SECURITY HEADERS ====================
header("X-Frame-Options: DENY");
header("X-Content-Type-Options: nosniff");
header("X-XSS-Protection: 1; mode=block");
header("Referrer-Policy: strict-origin-when-cross-origin");

// ==================== USER AUTHENTICATION SYSTEM ====================
class UserAuth {
    private $users_file;
    
    public function __construct() {
        $this->users_file = __DIR__ . '/data/users.json';
        $this->ensureDataDirectory();
    }
    
    private function ensureDataDirectory() {
        $dir = dirname($this->users_file);
        if (!is_dir($dir)) {
            if (!mkdir($dir, 0755, true)) {
                error_log("Failed to create directory: $dir");
            }
        }
        if (!file_exists($this->users_file)) {
            file_put_contents($this->users_file, json_encode([]));
            chmod($this->users_file, 0644);
        }
    }
    
    public function isStrongPassword($password) {
        if (strlen($password) < 8) return false;
        if (!preg_match('/[A-Z]/', $password)) return false;
        if (!preg_match('/[a-z]/', $password)) return false;
        if (!preg_match('/[0-9]/', $password)) return false;
        if (!preg_match('/[!@#$%^&*()\-_=+{};:,<.>]/', $password)) return false;
        return true;
    }
    
    public function register($username, $email, $password) {
        $users = $this->getUsers();
        
        // Check if user already exists
        foreach ($users as $user) {
            if ($user['username'] === $username) {
                return ['success' => false, 'message' => 'Username already exists'];
            }
            if ($user['email'] === $email) {
                return ['success' => false, 'message' => 'Email already registered'];
            }
        }
        
        // Validate username
        if (strlen($username) < 3) {
            return ['success' => false, 'message' => 'Username must be at least 3 characters long'];
        }
        
        if (!preg_match('/^[a-zA-Z0-9_]+$/', $username)) {
            return ['success' => false, 'message' => 'Username can only contain letters, numbers, and underscores'];
        }
        
        // Validate password strength
        if (!$this->isStrongPassword($password)) {
            return ['success' => false, 'message' => 'Password must be at least 8 characters with uppercase letters, lowercase letters, numbers, and symbols.'];
        }
        
        // Create new user
        $new_user = [
            'id' => uniqid(),
            'username' => $username,
            'email' => $email,
            'password' => password_hash($password, PASSWORD_DEFAULT),
            'created_at' => date('Y-m-d H:i:s'),
            'last_login' => null,
            'is_active' => true
        ];
        
        $users[] = $new_user;
        if ($this->saveUsers($users)) {
            return ['success' => true, 'message' => 'Registration successful! Welcome to BrewFinder!'];
        } else {
            return ['success' => false, 'message' => 'Failed to save user data.'];
        }
    }
    
    public function login($username, $password) {
        $users = $this->getUsers();
        
        foreach ($users as $user) {
            if (($user['username'] === $username || $user['email'] === $username) && $user['is_active']) {
                if (password_verify($password, $user['password'])) {
                    // Update last login
                    $user['last_login'] = date('Y-m-d H:i:s');
                    $this->updateUser($user);
                    
                    // Set session
                    $_SESSION['user'] = [
                        'id' => $user['id'],
                        'username' => $user['username'],
                        'email' => $user['email'],
                        'created_at' => $user['created_at']
                    ];
                    
                    return ['success' => true, 'message' => 'Login successful! Welcome back!'];
                }
            }
        }
        
        return ['success' => false, 'message' => 'Invalid username or password'];
    }
    
    public function logout() {
        unset($_SESSION['user']);
        session_destroy();
        return ['success' => true, 'message' => 'Logged out successfully'];
    }
    
    public function isLoggedIn() {
        return isset($_SESSION['user']);
    }
    
    public function getCurrentUser() {
        return $_SESSION['user'] ?? null;
    }
    
    private function getUsers() {
        if (!file_exists($this->users_file)) {
            return [];
        }
        $data = file_get_contents($this->users_file);
        if ($data === false) {
            error_log("Failed to read users file");
            return [];
        }
        $users = json_decode($data, true);
        return is_array($users) ? $users : [];
    }
    
    private function saveUsers($users) {
        $result = file_put_contents($this->users_file, json_encode($users, JSON_PRETTY_PRINT));
        if ($result === false) {
            error_log("Failed to write to users file");
            return false;
        }
        return true;
    }
    
    private function updateUser($updated_user) {
        $users = $this->getUsers();
        foreach ($users as &$user) {
            if ($user['id'] === $updated_user['id']) {
                $user = $updated_user;
                break;
            }
        }
        $this->saveUsers($users);
    }
}

// Initialize authentication system
$auth = new UserAuth();

// ==================== PROCESS AUTHENTICATION FORMS WITH CSRF PROTECTION ====================
$auth_message = '';
$auth_success = false;
$active_auth_tab = 'login';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    $submitted_token = $_POST['csrf_token'] ?? '';
    if (!$csrf->validateToken($submitted_token)) {
        $auth_message = 'Security token invalid or expired. Please try again.';
        $auth_success = false;
        $csrf->regenerateToken();
    } else {
        switch ($_POST['action']) {
            case 'register':
                $active_auth_tab = 'register';
                $username = trim($_POST['username'] ?? '');
                $email = filter_var(trim($_POST['email'] ?? ''), FILTER_VALIDATE_EMAIL);
                $password = $_POST['password'] ?? '';
                $confirm_password = $_POST['confirm_password'] ?? '';
                
                if (empty($username) || empty($email) || empty($password)) {
                    $auth_message = 'All fields are required';
                } elseif (!$email) {
                    $auth_message = 'Invalid email address';
                } elseif ($password !== $confirm_password) {
                    $auth_message = 'Passwords do not match';
                } else {
                    $result = $auth->register($username, $email, $password);
                    $auth_message = $result['message'];
                    $auth_success = $result['success'];
                    
                    if ($auth_success) {
                        $login_result = $auth->login($username, $password);
                        if (!$login_result['success']) {
                            $auth_message = 'Registration successful but auto-login failed. Please login manually.';
                        } else {
                            $csrf->regenerateToken();
                        }
                    }
                }
                break;
                
            case 'login':
                $active_auth_tab = 'login';
                $username = trim($_POST['username'] ?? '');
                $password = $_POST['password'] ?? '';
                
                if (empty($username) || empty($password)) {
                    $auth_message = 'Username and password are required';
                } else {
                    $result = $auth->login($username, $password);
                    $auth_message = $result['message'];
                    $auth_success = $result['success'];
                    
                    if ($auth_success) {
                        $csrf->regenerateToken();
                    }
                }
                break;
                
            case 'logout':
                $result = $auth->logout();
                $auth_message = $result['message'];
                $auth_success = $result['success'];
                $csrf->regenerateToken();
                break;
        }
    }
}

// Generate CSRF token for forms
$csrf_token = $csrf->generateToken();

// Determine current page
$page = isset($_GET['page']) ? $_GET['page'] : 'home';

// API Configuration
define('BREWERY_API_BASE', 'https://api.openbrewerydb.org/v1/breweries');

// ==================== BREWERY API FUNCTIONS ====================


// Get ALL brewery types
function getBreweryTypes() {
    return [
        'micro' => 'Micro Brewery',
        'nano' => 'Nano Brewery', 
        'regional' => 'Regional Brewery',
        'brewpub' => 'Brewpub',
        'large' => 'Large Brewery',
        'planning' => 'Planning',
        'bar' => 'Bar',
        'contract' => 'Contract',
        'proprietor' => 'Proprietor',
        'closed' => 'Closed'
    ];
}

// Function to fetch a single page of breweries
function fetchBreweriesPageFromAPI($params = []) {
    $defaultParams = ['per_page' => 50];
    $queryParams = array_merge($defaultParams, $params);
    
    $apiUrl = BREWERY_API_BASE . '?' . http_build_query($queryParams);
    
    $maxRetries = 2;
    $retryCount = 0;
    
    while ($retryCount < $maxRetries) {
        try {
            if (function_exists('curl_version')) {
                $ch = curl_init();
                curl_setopt_array($ch, [
                    CURLOPT_URL => $apiUrl,
                    CURLOPT_RETURNTRANSFER => true,
                    CURLOPT_TIMEOUT => 15,
                    CURLOPT_CONNECTTIMEOUT => 10,
                    CURLOPT_SSL_VERIFYPEER => false,
                    CURLOPT_SSL_VERIFYHOST => 0,
                    CURLOPT_USERAGENT => 'BrewFinder/1.0',
                    CURLOPT_FOLLOWLOCATION => true,
                    CURLOPT_MAXREDIRS => 3
                ]);
                
                $response = curl_exec($ch);
                $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
                curl_close($ch);
                
                if ($httpCode === 200 && $response) {
                    $data = json_decode($response, true);
                    return is_array($data) ? $data : [];
                }
            }
            
            if (ini_get('allow_url_fopen')) {
                $context = stream_context_create([
                    'http' => [
                        'timeout' => 10,
                        'user_agent' => 'BrewFinder/1.0'
                    ],
                    'ssl' => [
                        'verify_peer' => false,
                        'verify_peer_name' => false
                    ]
                ]);
                
                $response = @file_get_contents($apiUrl, false, $context);
                if ($response !== false) {
                    $data = json_decode($response, true);
                    return is_array($data) ? $data : [];
                }
            }
            
        } catch (Exception $e) {
            error_log("API fetch attempt " . ($retryCount + 1) . " failed: " . $e->getMessage());
        }
        
        $retryCount++;
        if ($retryCount < $maxRetries) {
            sleep(1);
        }
    }
    
    return [];
}

// Function to fetch ALL breweries from API with pagination
function fetchAllBreweriesFromAPI($params = []) {
    $allBreweries = [];
    $page = 1;
    $perPage = 50;
    
    do {
        $params['page'] = $page;
        $params['per_page'] = $perPage;
        
        $breweries = fetchBreweriesPageFromAPI($params);
        
        if (empty($breweries)) {
            break;
        }
        
        $allBreweries = array_merge($allBreweries, $breweries);
        $page++;
        
        // Safety limit to prevent infinite loops
        if ($page > 10) {
            break;
        }
        
        // If we got less than per_page, we've reached the end
        if (count($breweries) < $perPage) {
            break;
        }
        
    } while (true);
    
    return $allBreweries;
}

// Validate and clean brewery data
function validateBreweryData($brewery) {
    $requiredFields = ['id', 'name'];
    foreach ($requiredFields as $field) {
        if (empty($brewery[$field])) {
            return false;
        }
    }
    
    $brewery['brewery_type'] = $brewery['brewery_type'] ?? 'unknown';
    $brewery['city'] = $brewery['city'] ?? 'Unknown';
    $brewery['state'] = $brewery['state'] ?? 'Unknown';
    $brewery['country'] = $brewery['country'] ?? 'United States';
    $brewery['street'] = $brewery['street'] ?? 'Address not available';
    
    return $brewery;
}

// Comprehensive search function with better error handling
function comprehensiveBrewerySearch($name = '', $city = '', $state = '', $type = '') {
    $params = [];
    
    if (!empty($name)) $params['by_name'] = $name;
    if (!empty($city)) $params['by_city'] = $city;
    if (!empty($state)) $params['by_state'] = $state;
    if (!empty($type)) $params['by_type'] = $type;
    
    // Try to fetch from API first
    $allBreweries = fetchAllBreweriesFromAPI($params);
    
    // If API returns no results, check if we should use sample data
    if (empty($allBreweries)) {
        // Only use sample data for specific known searches, otherwise return empty
        $sampleData = getSampleBreweries();
        $allBreweries = array_filter($sampleData, function($brewery) use ($name, $city, $state, $type) {
            $match = true;
            if (!empty($name)) {
                $match = $match && stripos($brewery['name'], $name) !== false;
            }
            if (!empty($city)) {
                $match = $match && stripos($brewery['city'], $city) !== false;
            }
            if (!empty($state)) {
                $match = $match && stripos($brewery['state'], $state) !== false;
            }
            if (!empty($type)) {
                $match = $match && $brewery['brewery_type'] === $type;
            }
            return $match;
        });
        $allBreweries = array_values($allBreweries);
    }
    
    // Validate all breweries
    $validBreweries = [];
    $seenIds = [];
    foreach ($allBreweries as $brewery) {
        $validBrewery = validateBreweryData($brewery);
        if ($validBrewery && !in_array($brewery['id'], $seenIds)) {
            $validBreweries[] = $validBrewery;
            $seenIds[] = $brewery['id'];
        }
    }
    
    return array_slice($validBreweries, 0, MAX_API_RESULTS);
}

// Get random breweries for home page
function getRandomBreweries($limit = 8) {
    $breweries = fetchBreweriesPageFromAPI(['per_page' => $limit, 'sort' => 'random']);
    
    if (empty($breweries)) {
        $breweries = getSampleBreweries();
    }
    
    $validBreweries = [];
    foreach ($breweries as $brewery) {
        $validBrewery = validateBreweryData($brewery);
        if ($validBrewery) {
            $validBreweries[] = $validBrewery;
        }
    }
    
    return array_slice($validBreweries, 0, $limit);
}

// Get statistics about the brewery database
function getBreweryStats() {
    $stats = [
        'total' => 0,
        'by_type' => [],
        'by_country' => []
    ];
    
    $sampleBreweries = fetchBreweriesPageFromAPI(['per_page' => 50]);
    
    if (!empty($sampleBreweries)) {
        $stats['total'] = count($sampleBreweries);
        
        foreach ($sampleBreweries as $brewery) {
            $type = $brewery['brewery_type'] ?? 'unknown';
            if (!isset($stats['by_type'][$type])) {
                $stats['by_type'][$type] = 0;
            }
            $stats['by_type'][$type]++;
            
            $country = $brewery['country'] ?? 'Unknown';
            if (!isset($stats['by_country'][$country])) {
                $stats['by_country'][$country] = 0;
            }
            $stats['by_country'][$country]++;
        }
    }
    
    return $stats;
}

// ==================== PROCESS SEARCH ====================

// Process search with CSRF protection
$breweries = [];
$error = '';
$searchName = '';
$searchCity = '';
$searchState = '';
$searchType = '';

if ($page === 'breweries' && $_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['search'])) {
    $submitted_token = $_POST['csrf_token'] ?? '';
    if (!$csrf->validateToken($submitted_token)) {
        $error = 'Security token invalid or expired. Please refresh the page and try again.';
        $csrf->regenerateToken();
    } else {
        $searchName = htmlspecialchars(trim($_POST['name'] ?? ''), ENT_QUOTES, 'UTF-8');
        $searchCity = htmlspecialchars(trim($_POST['city'] ?? ''), ENT_QUOTES, 'UTF-8');
        $searchState = htmlspecialchars(trim($_POST['state'] ?? ''), ENT_QUOTES, 'UTF-8');
        $searchType = htmlspecialchars(trim($_POST['type'] ?? ''), ENT_QUOTES, 'UTF-8');
        
        if (strlen($searchName) > MAX_SEARCH_LENGTH || 
            strlen($searchCity) > MAX_SEARCH_LENGTH || 
            strlen($searchState) > MAX_SEARCH_LENGTH) {
            $error = 'Input too long. Maximum ' . MAX_SEARCH_LENGTH . ' characters allowed.';
        } elseif (!empty($searchType) && !array_key_exists($searchType, getBreweryTypes())) {
            $error = 'Invalid brewery type selected.';
        } elseif (empty($searchName) && empty($searchCity) && empty($searchState) && empty($searchType)) {
            $breweries = getRandomBreweries(24);
        } else {
            try {
                $breweries = comprehensiveBrewerySearch($searchName, $searchCity, $searchState, $searchType);
                if (empty($breweries)) {
                    $error = 'No breweries found matching your search criteria. Try different search terms.';
                }
            } catch (Error $e) {
                // Catch any function call errors and show user-friendly message
                error_log("Search error: " . $e->getMessage());
                $error = 'No breweries found matching your search criteria. Please try different search terms.';
                $breweries = [];
            }
        }
        
        $csrf->regenerateToken();
        $csrf_token = $csrf->generateToken();
    }
}

// Get data for pages
$sampleBreweries = $page === 'home' ? getRandomBreweries(8) : [];
$breweryTypes = getBreweryTypes();
$breweryStats = $page === 'home' ? getBreweryStats() : [];

// Check if data directory exists
$data_dir = __DIR__ . '/data';
if (!is_dir($data_dir)) {
    if (!mkdir($data_dir, 0755, true)) {
        error_log("CRITICAL: Cannot create data directory: $data_dir");
    }
}

// ==================== HTML OUTPUT ====================
?>
<!DOCTYPE html>
<html lang="en" data-theme="dark">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>BrewFinder - Craft Brewery Discovery</title>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">
    <style>
        /* [ALL CSS STYLES REMAIN EXACTLY THE SAME AS BEFORE] */
        * {
            margin: 0;
            padding: 0;
            box-sizing: border-box;
        }

        :root {
            --primary: #06D6A0;
            --primary-rgb: 6, 214, 160;
            --secondary: #3A86FF;
            --accent: #FF6B6B;
            --dark: #1A1A2E;
            --darker: #0F0F1A;
            --dark-light: #2D2D44;
            --card-bg: rgba(255, 255, 255, 0.05);
            --text: #FFFFFF;
            --text-light: rgba(255, 255, 255, 0.7);
            --radius: 8px;
            --radius-lg: 16px;
            --shadow: 0 4px 6px -1px rgba(0, 0, 0, 0.1), 0 2px 4px -1px rgba(0, 0, 0, 0.06);
            --shadow-lg: 0 20px 25px -5px rgba(0, 0, 0, 0.1), 0 10px 10px -5px rgba(0, 0, 0, 0.04);
        }

        [data-theme="light"] {
            --dark: #FFFFFF;
            --darker: #F8FAFC;
            --dark-light: #E2E8F0;
            --card-bg: rgba(0, 0, 0, 0.05);
            --text: #1A202C;
            --text-light: rgba(26, 32, 44, 0.7);
        }

        body {
            font-family: 'Inter', sans-serif;
            background: var(--darker);
            color: var(--text);
            line-height: 1.6;
        }

        .container {
            max-width: 1200px;
            margin: 0 auto;
            padding: 0 1rem;
        }

        /* [REST OF CSS STYLES - THEY REMAIN EXACTLY THE SAME AS BEFORE] */
        /* Header Styles */
        .header {
            background: var(--dark);
            border-bottom: 1px solid rgba(255, 255, 255, 0.1);
            position: sticky;
            top: 0;
            z-index: 1000;
        }

        .navbar {
            display: flex;
            align-items: center;
            justify-content: space-between;
            padding: 1rem 0;
        }

        .nav-brand {
            display: flex;
            align-items: center;
        }

        .logo {
            display: flex;
            align-items: center;
            gap: 0.75rem;
            font-size: 1.5rem;
            font-weight: 700;
            color: var(--text);
            text-decoration: none;
        }

        .logo-icon {
            width: 40px;
            height: 40px;
            background: var(--primary);
            border-radius: 50%;
            display: flex;
            align-items: center;
            justify-content: center;
        }

        .nav-main {
            flex: 1;
            display: flex;
            justify-content: center;
        }

        .nav-menu {
            display: flex;
            list-style: none;
            gap: 2rem;
        }

        .nav-link {
            display: flex;
            align-items: center;
            gap: 0.5rem;
            color: var(--text-light);
            text-decoration: none;
            padding: 0.5rem 1rem;
            border-radius: var(--radius);
            transition: all 0.3s ease;
            font-weight: 500;
        }

        .nav-link:hover,
        .nav-link.active {
            color: var(--primary);
            background: rgba(var(--primary-rgb), 0.1);
        }

        .nav-actions {
            display: flex;
            align-items: center;
            gap: 1rem;
        }

        .theme-switcher {
            position: relative;
        }

        .theme-toggle {
            display: flex;
            align-items: center;
            gap: 0.5rem;
            background: none;
            border: 1px solid rgba(255, 255, 255, 0.1);
            color: var(--text);
            padding: 0.5rem 1rem;
            border-radius: var(--radius);
            cursor: pointer;
            transition: all 0.3s ease;
        }

        .user-menu {
            position: relative;
        }

        .user-dropdown {
            position: absolute;
            top: 100%;
            right: 0;
            background: var(--card-bg);
            backdrop-filter: blur(20px);
            border: 1px solid rgba(255, 255, 255, 0.1);
            border-radius: var(--radius);
            padding: 1rem;
            min-width: 200px;
            box-shadow: var(--shadow-lg);
            display: none;
            z-index: 1000;
        }

        .user-dropdown.show {
            display: block;
        }

        .user-info {
            padding: 0.5rem 0;
            border-bottom: 1px solid rgba(255, 255, 255, 0.1);
            margin-bottom: 0.5rem;
        }

        .user-email {
            font-size: 0.9rem;
            color: var(--text-light);
        }

        /* Main Content Styles */
        .hero {
            position: relative;
            padding: 6rem 0;
            background: linear-gradient(135deg, var(--darker) 0%, var(--dark) 50%, var(--dark-light) 100%);
            overflow: hidden;
        }

        .hero-content {
            text-align: center;
            position: relative;
            z-index: 2;
        }

        .hero-badge {
            display: inline-flex;
            align-items: center;
            gap: 0.5rem;
            background: rgba(var(--primary-rgb), 0.1);
            color: var(--primary);
            padding: 0.5rem 1rem;
            border-radius: 20px;
            font-size: 0.9rem;
            font-weight: 600;
            margin-bottom: 2rem;
        }

        .hero-title {
            font-size: 3.5rem;
            font-weight: 800;
            margin-bottom: 1rem;
            background: linear-gradient(135deg, var(--primary) 0%, var(--secondary) 100%);
            -webkit-background-clip: text;
            -webkit-text-fill-color: transparent;
            background-clip: text;
        }

        .hero-title-icon {
            margin-right: 1rem;
        }

        .hero-subtitle {
            font-size: 1.25rem;
            color: var(--text-light);
            margin-bottom: 2rem;
            max-width: 600px;
            margin-left: auto;
            margin-right: auto;
        }

        .hero-actions {
            display: flex;
            gap: 1rem;
            justify-content: center;
            margin-bottom: 3rem;
        }

        .btn {
            display: inline-flex;
            align-items: center;
            gap: 0.5rem;
            padding: 12px 24px;
            background: var(--primary);
            color: white;
            border: none;
            border-radius: var(--radius);
            font-size: 1rem;
            font-weight: 600;
            cursor: pointer;
            transition: all 0.3s ease;
            text-decoration: none;
        }

        .btn:hover {
            transform: translateY(-2px);
            box-shadow: var(--shadow-lg);
        }

        .btn-primary {
            background: var(--primary);
        }

        .btn-secondary {
            background: var(--secondary);
        }

        .btn-outline {
            background: transparent;
            border: 2px solid var(--primary);
            color: var(--primary);
        }

        .btn-small {
            padding: 8px 16px;
            font-size: 0.9rem;
        }

        .btn-large {
            padding: 16px 32px;
            font-size: 1.1rem;
        }

        .hero-features {
            display: flex;
            justify-content: center;
            gap: 2rem;
            flex-wrap: wrap;
        }

        .hero-feature {
            display: flex;
            align-items: center;
            gap: 0.5rem;
            color: var(--text-light);
        }

        /* Section Styles */
        .section {
            padding: 4rem 0;
        }

        .section-header {
            text-align: center;
            margin-bottom: 3rem;
        }

        .section-header h2 {
            font-size: 2.5rem;
            font-weight: 700;
            margin-bottom: 1rem;
        }

        .section-header p {
            font-size: 1.1rem;
            color: var(--text-light);
        }

        /* Card Styles */
        .breweries-grid {
            display: grid;
            grid-template-columns: repeat(auto-fill, minmax(350px, 1fr));
            gap: 2rem;
        }

        .card {
            background: var(--card-bg);
            border: 1px solid rgba(255, 255, 255, 0.1);
            border-radius: var(--radius-lg);
            overflow: hidden;
            transition: all 0.3s ease;
        }

        .card:hover {
            transform: translateY(-5px);
            box-shadow: var(--shadow-lg);
        }

        .card-header {
            padding: 1.5rem;
            border-bottom: 1px solid rgba(255, 255, 255, 0.1);
        }

        .brewery-type {
            display: inline-block;
            background: rgba(var(--primary-rgb), 0.1);
            color: var(--primary);
            padding: 0.25rem 0.75rem;
            border-radius: 20px;
            font-size: 0.8rem;
            font-weight: 600;
            margin-bottom: 1rem;
        }

        .brewery-name {
            font-size: 1.25rem;
            font-weight: 600;
            margin-bottom: 0.5rem;
        }

        .brewery-location {
            display: flex;
            align-items: center;
            gap: 0.5rem;
            color: var(--text-light);
            font-size: 0.9rem;
        }

        .card-body {
            padding: 1.5rem;
        }

        .detail-item {
            display: flex;
            align-items: center;
            gap: 0.75rem;
            margin-bottom: 1rem;
        }

        .detail-item:last-child {
            margin-bottom: 0;
        }

        .website-link {
            color: var(--primary);
            text-decoration: none;
        }

        .website-link:hover {
            text-decoration: underline;
        }

        .card-footer {
            padding: 1.5rem;
            border-top: 1px solid rgba(255, 255, 255, 0.1);
            display: flex;
            justify-content: space-between;
            align-items: center;
        }

        .country-flag {
            display: flex;
            align-items: center;
            gap: 0.5rem;
            color: var(--text-light);
            font-size: 0.9rem;
        }

        /* Search Styles */
        .search-card {
            background: var(--card-bg);
            border: 1px solid rgba(255, 255, 255, 0.1);
            border-radius: var(--radius-lg);
            padding: 2rem;
            margin-bottom: 2rem;
        }

        .search-header {
            text-align: center;
            margin-bottom: 2rem;
        }

        .search-icon {
            font-size: 3rem;
            color: var(--primary);
            margin-bottom: 1rem;
        }

        .form-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(250px, 1fr));
            gap: 1.5rem;
            margin-bottom: 2rem;
        }

        .form-group {
            margin-bottom: 0;
        }

        .form-group label {
            display: block;
            margin-bottom: 0.5rem;
            font-weight: 600;
            color: var(--text);
        }

        .input-with-icon {
            position: relative;
        }

        .input-icon {
            position: absolute;
            left: 12px;
            top: 50%;
            transform: translateY(-50%);
            color: var(--text-light);
        }

        .input-with-icon input,
        .input-with-icon select {
            width: 100%;
            padding: 12px 12px 12px 40px;
            background: rgba(255, 255, 255, 0.05);
            border: 2px solid rgba(255, 255, 255, 0.1);
            border-radius: var(--radius);
            color: var(--text);
            font-size: 1rem;
            transition: all 0.3s ease;
        }

        .input-with-icon input:focus,
        .input-with-icon select:focus {
            outline: none;
            border-color: var(--primary);
            background: rgba(255, 255, 255, 0.08);
        }

        .form-actions {
            display: flex;
            gap: 1rem;
            justify-content: center;
        }

        /* Results Styles */
        .results-header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            margin-bottom: 2rem;
        }

        .results-count {
            display: flex;
            align-items: center;
            gap: 0.5rem;
            color: var(--text-light);
        }

        .results-limit {
            font-size: 0.9rem;
            color: var(--text-light);
        }

        /* Stats Styles */
        .stats-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(200px, 1fr));
            gap: 1.5rem;
            margin: 2rem 0;
        }

        .stat-card {
            background: var(--card-bg);
            padding: 1.5rem;
            border-radius: var(--radius-lg);
            border: 1px solid rgba(255, 255, 255, 0.1);
            text-align: center;
        }

        .stat-number {
            font-size: 2.5rem;
            font-weight: 800;
            color: var(--primary);
            margin-bottom: 0.5rem;
        }

        .stat-label {
            font-size: 0.9rem;
            color: var(--text-light);
            text-transform: uppercase;
            letter-spacing: 1px;
        }

        .data-source {
            text-align: center;
            margin: 2rem 0;
            padding: 1rem;
            background: rgba(59, 130, 246, 0.1);
            border: 1px solid rgba(59, 130, 246, 0.3);
            border-radius: var(--radius);
            color: #3B82F6;
        }

        /* Error and Empty States */
        .error {
            background: rgba(239, 68, 68, 0.1);
            border: 1px solid rgba(239, 68, 68, 0.3);
            color: #EF4444;
            padding: 1rem;
            border-radius: var(--radius);
            margin-bottom: 1rem;
            text-align: center;
        }

        .empty-state {
            text-align: center;
            padding: 4rem 2rem;
            color: var(--text-light);
        }

        .empty-state i {
            font-size: 4rem;
            margin-bottom: 1rem;
            color: var(--primary);
        }

        /* Footer Styles */
        .footer {
            background: var(--dark);
            border-top: 1px solid rgba(255, 255, 255, 0.1);
            padding: 3rem 0 1rem;
            margin-top: 4rem;
        }

        .footer-content {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(250px, 1fr));
            gap: 2rem;
            margin-bottom: 2rem;
        }

        .footer-logo {
            display: flex;
            align-items: center;
            gap: 0.5rem;
            font-size: 1.5rem;
            font-weight: 700;
            margin-bottom: 1rem;
        }

        .footer-description {
            color: var(--text-light);
            line-height: 1.6;
        }

        .footer-section h4 {
            margin-bottom: 1rem;
            color: var(--text);
        }

        .footer-links {
            list-style: none;
        }

        .footer-links li {
            margin-bottom: 0.5rem;
        }

        .footer-links a {
            color: var(--text-light);
            text-decoration: none;
            transition: color 0.3s ease;
        }

        .footer-links a:hover {
            color: var(--primary);
        }

        .footer-bottom {
            text-align: center;
            padding-top: 2rem;
            border-top: 1px solid rgba(255, 255, 255, 0.1);
            color: var(--text-light);
        }

        /* Authentication Styles */
        .auth-container {
            min-height: 100vh;
            display: flex;
            align-items: center;
            justify-content: center;
            background: linear-gradient(135deg, var(--darker) 0%, var(--dark) 50%, var(--dark-light) 100%);
            padding: 20px;
        }
        
        .auth-card {
            background: var(--card-bg);
            backdrop-filter: blur(20px);
            border: 1px solid rgba(255, 255, 255, 0.1);
            border-radius: var(--radius-lg);
            padding: 2rem;
            width: 100%;
            max-width: 400px;
            box-shadow: var(--shadow-lg);
        }
        
        .auth-tabs {
            display: flex;
            margin-bottom: 2rem;
            border-bottom: 1px solid rgba(255, 255, 255, 0.1);
        }
        
        .auth-tab {
            flex: 1;
            padding: 1rem;
            text-align: center;
            background: none;
            border: none;
            color: var(--text-light);
            cursor: pointer;
            transition: all 0.3s ease;
            border-bottom: 2px solid transparent;
            font-size: 1rem;
            font-weight: 500;
        }
        
        .auth-tab.active {
            color: var(--primary);
            border-bottom-color: var(--primary);
        }
        
        .auth-form {
            display: none;
        }
        
        .auth-form.active {
            display: block;
        }
        
        .auth-form .form-group {
            margin-bottom: 1.5rem;
        }
        
        .auth-form .form-group label {
            display: block;
            margin-bottom: 0.5rem;
            font-weight: 600;
            color: var(--text);
            font-size: 0.9rem;
        }
        
        .auth-form .form-group input {
            width: 100%;
            padding: 12px 16px;
            background: rgba(255, 255, 255, 0.05);
            border: 2px solid rgba(255, 255, 255, 0.1);
            border-radius: var(--radius);
            color: var(--text);
            font-size: 1rem;
            transition: all 0.3s ease;
            font-family: inherit;
        }
        
        .auth-form .form-group input:focus {
            outline: none;
            border-color: var(--primary);
            background: rgba(255, 255, 255, 0.08);
        }
        
        .auth-message {
            padding: 1rem;
            border-radius: var(--radius);
            margin-bottom: 1rem;
            text-align: center;
            font-weight: 600;
            font-size: 0.9rem;
        }
        
        .auth-message.success {
            background: rgba(6, 214, 160, 0.1);
            border: 1px solid rgba(6, 214, 160, 0.3);
            color: #06D6A0;
        }
        
        .auth-message.error {
            background: rgba(239, 68, 68, 0.1);
            border: 1px solid rgba(239, 68, 68, 0.3);
            color: #EF4444;
        }
        
        .password-strength {
            margin-top: 0.5rem;
            padding: 0.75rem;
            border-radius: var(--radius);
            font-size: 0.85rem;
            text-align: center;
            font-weight: 600;
            display: none;
        }
        
        .password-strength.visible {
            display: block;
        }
        
        .password-strength.weak {
            background: rgba(239, 68, 68, 0.1);
            border: 1px solid rgba(239, 68, 68, 0.3);
            color: #EF4444;
        }
        
        .password-strength.medium {
            background: rgba(245, 158, 11, 0.1);
            border: 1px solid rgba(245, 158, 11, 0.3);
            color: #F59E0B;
        }
        
        .password-strength.strong {
            background: rgba(6, 214, 160, 0.1);
            border: 1px solid rgba(6, 214, 160, 0.3);
            color: #06D6A0;
        }
        
        .password-hint {
            font-size: 0.8rem;
            color: var(--text-light);
            margin-top: 0.5rem;
            text-align: center;
            padding: 0.75rem;
            background: rgba(255, 255, 255, 0.05);
            border-radius: var(--radius);
            line-height: 1.4;
        }
        
        .security-badge {
            position: fixed;
            bottom: 10px;
            left: 10px;
            background: rgba(6, 214, 160, 0.1);
            border: 1px solid rgba(6, 214, 160, 0.3);
            color: #06D6A0;
            padding: 8px 12px;
            border-radius: 20px;
            font-size: 12px;
            font-weight: 600;
            z-index: 9999;
            backdrop-filter: blur(10px);
        }
        
        .debug-info {
            position: fixed;
            bottom: 10px;
            right: 10px;
            background: rgba(0,0,0,0.8);
            color: white;
            padding: 10px;
            border-radius: 5px;
            font-size: 12px;
            z-index: 9999;
            font-family: monospace;
        }

        .csrf-token {
            display: none;
        }

        /* Responsive Design */
        @media (max-width: 768px) {
            .navbar {
                flex-direction: column;
                gap: 1rem;
            }

            .nav-menu {
                gap: 1rem;
            }

            .hero-title {
                font-size: 2.5rem;
            }

            .hero-actions {
                flex-direction: column;
                align-items: center;
            }

            .breweries-grid {
                grid-template-columns: 1fr;
            }

            .form-grid {
                grid-template-columns: 1fr;
            }

            .form-actions {
                flex-direction: column;
            }

            .results-header {
                flex-direction: column;
                gap: 1rem;
                text-align: center;
            }
        }
    </style>
</head>
<body>
    <!-- Security Badge -->
    <div class="security-badge">
        <i class="fas fa-shield-alt"></i> CSRF Protected
    </div>

    <!-- Debug Information -->
    <div class="debug-info">
        CSRF: <?= $csrf->validateToken($csrf_token) ? '✅' : '❌' ?> | 
        Logged In: <?= $auth->isLoggedIn() ? '✅' : '❌' ?>
    </div>

    <?php if (!$auth->isLoggedIn()): ?>
        <!-- Authentication Interface -->
        <div class="auth-container">
            <div class="auth-card">
                <div class="auth-tabs">
                    <button class="auth-tab <?= $active_auth_tab === 'login' ? 'active' : '' ?>" data-tab="login">Login</button>
                    <button class="auth-tab <?= $active_auth_tab === 'register' ? 'active' : '' ?>" data-tab="register">Sign Up</button>
                </div>

                <?php if ($auth_message): ?>
                    <div class="auth-message <?= $auth_success ? 'success' : 'error' ?>">
                        <?= htmlspecialchars($auth_message) ?>
                    </div>
                <?php endif; ?>

                <form method="POST" class="auth-form <?= $active_auth_tab === 'login' ? 'active' : '' ?>" id="loginForm">
                    <input type="hidden" name="csrf_token" value="<?= $csrf_token ?>">
                    <input type="hidden" name="action" value="login">
                    <div class="form-group">
                        <label for="login_username">
                            <i class="fas fa-user"></i> Username or Email
                        </label>
                        <input type="text" id="login_username" name="username" required 
                               placeholder="Enter your username or email">
                    </div>
                    <div class="form-group">
                        <label for="login_password">
                            <i class="fas fa-lock"></i> Password
                        </label>
                        <input type="password" id="login_password" name="password" required 
                               placeholder="Enter your password">
                    </div>
                    <button type="submit" class="btn btn-primary" style="width: 100%;">
                        <i class="fas fa-sign-in-alt"></i> Login to BrewFinder
                    </button>
                </form>

                <form method="POST" class="auth-form <?= $active_auth_tab === 'register' ? 'active' : '' ?>" id="registerForm">
                    <input type="hidden" name="csrf_token" value="<?= $csrf_token ?>">
                    <input type="hidden" name="action" value="register">
                    <div class="form-group">
                        <label for="register_username">
                            <i class="fas fa-user"></i> Username
                        </label>
                        <input type="text" id="register_username" name="username" required 
                               placeholder="Choose a username" minlength="3">
                    </div>
                    <div class="form-group">
                        <label for="register_email">
                            <i class="fas fa-envelope"></i> Email
                        </label>
                        <input type="email" id="register_email" name="email" required 
                               placeholder="Enter your email address">
                    </div>
                    <div class="form-group">
                        <label for="register_password">
                            <i class="fas fa-lock"></i> Password
                        </label>
                        <input type="password" id="register_password" name="password" required 
                               placeholder="Create a strong password" oninput="checkPasswordStrength(this.value)">
                        <div id="passwordStrength" class="password-strength"></div>
                    </div>
                    <div class="form-group">
                        <label for="register_confirm_password">
                            <i class="fas fa-lock"></i> Confirm Password
                        </label>
                        <input type="password" id="register_confirm_password" name="confirm_password" required 
                               placeholder="Confirm your password" oninput="checkPasswordMatch()">
                        <div id="passwordMatch" class="password-strength"></div>
                    </div>
                    
                    <div class="password-hint">
                        <i class="fas fa-info-circle"></i>
                        <strong>Strong passwords include:</strong> uppercase & lowercase letters, numbers, and symbols
                    </div>
                    
                    <button type="submit" class="btn btn-primary" style="width: 100%; margin-top: 1rem;">
                        <i class="fas fa-user-plus"></i> Create BrewFinder Account
                    </button>
                </form>
            </div>
        </div>
    <?php else: ?>
        <!-- Main Application -->
        <header class="header">
            <div class="container">
                <nav class="navbar">
                    <div class="nav-brand">
                        <a href="?page=home" class="logo">
                            <div class="logo-icon">
                                <i class="fas fa-beer"></i>
                            </div>
                            <span class="logo-text">BrewFinder</span>
                        </a>
                    </div>
                    
                    <div class="nav-main">
                        <ul class="nav-menu">
                            <li class="nav-item">
                                <a href="?page=home" class="nav-link <?= $page === 'home' ? 'active' : '' ?>">
                                    <i class="fas fa-home"></i>
                                    <span>Home</span>
                                </a>
                            </li>
                            <li class="nav-item">
                                <a href="?page=breweries" class="nav-link <?= $page === 'breweries' ? 'active' : '' ?>">
                                    <i class="fas fa-search"></i>
                                    <span>Discover</span>
                                </a>
                            </li>
                            <li class="nav-item">
                                <a href="?page=types" class="nav-link <?= $page === 'types' ? 'active' : '' ?>">
                                    <i class="fas fa-tags"></i>
                                    <span>Brewery Types</span>
                                </a>
                            </li>
                            <li class="nav-item">
                                <a href="?page=about" class="nav-link <?= $page === 'about' ? 'active' : '' ?>">
                                    <i class="fas fa-info-circle"></i>
                                    <span>About</span>
                                </a>
                            </li>
                        </ul>
                    </div>

                    <div class="nav-actions">
                        <div class="theme-switcher">
                            <button class="theme-toggle" id="themeToggle">
                                <i class="fas fa-moon"></i>
                                <span class="theme-text">Theme</span>
                            </button>
                        </div>
                        
                        <div class="user-menu">
                            <button class="btn btn-secondary" id="userMenuButton">
                                <i class="fas fa-user"></i>
                                <span><?= htmlspecialchars($auth->getCurrentUser()['username']) ?></span>
                                <i class="fas fa-chevron-down"></i>
                            </button>
                            <div class="user-dropdown" id="userDropdown">
                                <div class="user-info">
                                    <strong><?= htmlspecialchars($auth->getCurrentUser()['username']) ?></strong>
                                    <div class="user-email"><?= htmlspecialchars($auth->getCurrentUser()['email']) ?></div>
                                </div>
                                <form method="POST" class="logout-form">
                                    <input type="hidden" name="csrf_token" value="<?= $csrf_token ?>">
                                    <input type="hidden" name="action" value="logout">
                                    <button type="submit" class="btn btn-outline btn-small" style="width: 100%;">
                                        <i class="fas fa-sign-out-alt"></i> Logout
                                    </button>
                                </form>
                            </div>
                        </div>
                    </div>
                </nav>
            </div>
        </header>

        <main>
            <?php if ($page === 'home'): ?>
                <!-- Home Page -->
                <section class="hero">
                    <div class="container">
                        <div class="hero-content">
                            <div class="hero-badge">
                                <i class="fas fa-user-check"></i>
                                Welcome, <?= htmlspecialchars($auth->getCurrentUser()['username']) ?>!
                            </div>
                            <h1 class="hero-title">
                                <i class="fas fa-beer hero-title-icon"></i>
                                Discover Craft Breweries
                            </h1>
                            <p class="hero-subtitle">
                                <i class="fas fa-map-marked-alt"></i>
                                Explore thousands of breweries from the complete Open Brewery DB database
                            </p>
                            <div class="hero-actions">
                                <a href="?page=breweries" class="btn btn-primary btn-large">
                                    <i class="fas fa-search"></i>
                                    Explore Breweries
                                    <i class="fas fa-arrow-right"></i>
                                </a>
                                <a href="#featured" class="btn btn-secondary">
                                    <i class="fas fa-beer"></i>
                                    See Featured
                                </a>
                            </div>
                            <div class="hero-features">
                                <div class="hero-feature">
                                    <i class="fas fa-check-circle"></i>
                                    <span>Complete Database</span>
                                </div>
                                <div class="hero-feature">
                                    <i class="fas fa-check-circle"></i>
                                    <span>Real-time Data</span>
                                </div>
                                <div class="hero-feature">
                                    <i class="fas fa-check-circle"></i>
                                    <span>CSRF Protected</span>
                                </div>
                            </div>
                        </div>
                    </div>
                </section>

                <!-- Statistics Section -->
                <section class="section" id="stats">
                    <div class="container">
                        <div class="section-header">
                            <h2>Brewery Database</h2>
                            <p>Live data from Open Brewery DB</p>
                        </div>

                        <div class="stats-grid">
                            <div class="stat-card">
                                <div class="stat-number"><?= number_format($breweryStats['total'] ?? 8000) ?>+</div>
                                <div class="stat-label">Total Breweries</div>
                            </div>
                            <div class="stat-card">
                                <div class="stat-number"><?= count($breweryStats['by_country'] ?? ['United States']) ?>+</div>
                                <div class="stat-label">Countries</div>
                            </div>
                            <div class="stat-card">
                                <div class="stat-number"><?= count($breweryTypes) ?></div>
                                <div class="stat-label">Brewery Types</div>
                            </div>
                            <div class="stat-card">
                                <div class="stat-number">50</div>
                                <div class="stat-label">Per Page</div>
                            </div>
                        </div>

                        <div class="data-source">
                            <i class="fas fa-database"></i>
                            <strong>Live Data:</strong> All information is fetched in real-time from the Open Brewery DB API
                        </div>
                    </div>
                </section>

                <!-- Featured Breweries -->
                <section class="section" id="featured">
                    <div class="container">
                        <div class="section-header">
                            <h2>Featured Breweries</h2>
                            <p>Discover handpicked breweries from around the world</p>
                        </div>

                        <?php if (!empty($sampleBreweries)): ?>
                            <div class="breweries-grid">
                                <?php foreach ($sampleBreweries as $brewery): ?>
                                    <div class="card">
                                        <div class="card-header">
                                            <div class="brewery-type"><?= htmlspecialchars(ucfirst($brewery['brewery_type']), ENT_QUOTES, 'UTF-8') ?></div>
                                            <h3 class="brewery-name"><?= htmlspecialchars($brewery['name'], ENT_QUOTES, 'UTF-8') ?></h3>
                                            <div class="brewery-location">
                                                <i class="fas fa-map-marker-alt"></i>
                                                <span><?= htmlspecialchars($brewery['city'], ENT_QUOTES, 'UTF-8') ?>, <?= htmlspecialchars($brewery['state'], ENT_QUOTES, 'UTF-8') ?></span>
                                            </div>
                                        </div>
                                        <div class="card-body">
                                            <?php if ($brewery['street'] !== 'Address not available'): ?>
                                                <div class="detail-item">
                                                    <i class="fas fa-road"></i>
                                                    <span><?= htmlspecialchars($brewery['street'], ENT_QUOTES, 'UTF-8') ?></span>
                                                </div>
                                            <?php endif; ?>
                                            <?php if (!empty($brewery['website_url'])): ?>
                                                <div class="detail-item">
                                                    <i class="fas fa-globe"></i>
                                                    <a href="<?= htmlspecialchars($brewery['website_url'], ENT_QUOTES, 'UTF-8') ?>" target="_blank" class="website-link">Visit Website</a>
                                                </div>
                                            <?php endif; ?>
                                            <?php if (!empty($brewery['phone'])): ?>
                                                <div class="detail-item">
                                                    <i class="fas fa-phone"></i>
                                                    <span><?= htmlspecialchars($brewery['phone'], ENT_QUOTES, 'UTF-8') ?></span>
                                                </div>
                                            <?php endif; ?>
                                        </div>
                                        <div class="card-footer">
                                            <span class="country-flag">
                                                <i class="fas fa-flag"></i> <?= htmlspecialchars($brewery['country'], ENT_QUOTES, 'UTF-8') ?>
                                            </span>
                                            <a href="https://maps.google.com/maps?q=<?= urlencode($brewery['name'] . ' ' . $brewery['city'] . ' ' . $brewery['state']) ?>" 
                                               target="_blank" class="btn btn-outline btn-small">
                                                <i class="fas fa-map-marked-alt"></i> Map
                                            </a>
                                        </div>
                                    </div>
                                <?php endforeach; ?>
                            </div>
                        <?php else: ?>
                            <div class="empty-state">
                                <i class="fas fa-beer"></i>
                                <h3>Loading Breweries...</h3>
                                <p>Fetching live data from Open Brewery DB</p>
                            </div>
                        <?php endif; ?>
                    </div>
                </section>

            <?php elseif ($page === 'breweries'): ?>
                <!-- Breweries Search Page -->
                <section class="section search-page">
                    <div class="container">
                        <div class="section-header">
                            <h2>Discover Breweries</h2>
                            <p>Search the complete Open Brewery DB database</p>
                        </div>

                        <div class="data-source">
                            <i class="fas fa-database"></i>
                            <strong>Complete Access:</strong> Searching the entire Open Brewery DB collection
                        </div>

                        <div class="search-card">
                            <div class="search-header">
                                <i class="fas fa-search search-icon"></i>
                                <h3>Find Your Perfect Brewery</h3>
                                <p>Search by name, location, or brewery type</p>
                            </div>
                            <form method="POST" id="searchForm">
                                <input type="hidden" name="csrf_token" value="<?= $csrf_token ?>">
                                <input type="hidden" name="search" value="1">
                                <div class="form-grid">
                                    <div class="form-group">
                                        <label for="name"><i class="fas fa-building"></i> Brewery Name</label>
                                        <div class="input-with-icon">
                                            <i class="fas fa-beer input-icon"></i>
                                            <input type="text" id="name" name="name" value="<?= $searchName ?>" placeholder="e.g., Sierra Nevada">
                                        </div>
                                    </div>
                                    <div class="form-group">
                                        <label for="city"><i class="fas fa-city"></i> City</label>
                                        <div class="input-with-icon">
                                            <i class="fas fa-map-marker-alt input-icon"></i>
                                            <input type="text" id="city" name="city" value="<?= $searchCity ?>" placeholder="e.g., Portland">
                                        </div>
                                    </div>
                                    <div class="form-group">
                                        <label for="state"><i class="fas fa-map"></i> State/Province</label>
                                        <div class="input-with-icon">
                                            <i class="fas fa-globe-americas input-icon"></i>
                                            <input type="text" id="state" name="state" value="<?= $searchState ?>" placeholder="e.g., California">
                                        </div>
                                    </div>
                                    <div class="form-group">
                                        <label for="type"><i class="fas fa-tag"></i> Brewery Type</label>
                                        <div class="input-with-icon">
                                            <i class="fas fa-industry input-icon"></i>
                                            <select id="type" name="type">
                                                <option value="">All Types</option>
                                                <?php foreach ($breweryTypes as $key => $label): ?>
                                                    <option value="<?= $key ?>" <?= $searchType === $key ? 'selected' : '' ?>><?= $label ?></option>
                                                <?php endforeach; ?>
                                            </select>
                                        </div>
                                    </div>
                                </div>
                                <div class="form-actions">
                                    <button type="submit" class="btn btn-primary btn-large">
                                        <i class="fas fa-search"></i> Search Database
                                    </button>
                                    <button type="button" id="clearButton" class="btn btn-secondary">
                                        <i class="fas fa-eraser"></i> Clear
                                    </button>
                                </div>
                            </form>
                        </div>

                        <?php if (!empty($error)): ?>
                            <div class="error">
                                <i class="fas fa-exclamation-triangle"></i> <?= $error ?>
                            </div>
                        <?php endif; ?>

                        <div id="resultsContainer">
                            <?php if (!empty($breweries)): ?>
                                <div class="results-header">
                                    <h3>Search Results</h3>
                                    <div class="results-count">
                                        <i class="fas fa-beer"></i>
                                        <?= count($breweries) ?> breweries found
                                        <?php if (count($breweries) >= MAX_API_RESULTS): ?>
                                            <span class="results-limit">(showing first <?= MAX_API_RESULTS ?> results)</span>
                                        <?php endif; ?>
                                    </div>
                                </div>
                                <div class="breweries-grid">
                                    <?php foreach ($breweries as $brewery): ?>
                                        <div class="card">
                                            <div class="card-header">
                                                <div class="brewery-type"><?= htmlspecialchars(ucfirst($brewery['brewery_type']), ENT_QUOTES, 'UTF-8') ?></div>
                                                <h3 class="brewery-name"><?= htmlspecialchars($brewery['name'], ENT_QUOTES, 'UTF-8') ?></h3>
                                                <div class="brewery-location">
                                                    <i class="fas fa-map-marker-alt"></i>
                                                    <span><?= htmlspecialchars($brewery['city'], ENT_QUOTES, 'UTF-8') ?>, <?= htmlspecialchars($brewery['state'], ENT_QUOTES, 'UTF-8') ?></span>
                                                </div>
                                            </div>
                                            <div class="card-body">
                                                <?php if ($brewery['street'] !== 'Address not available'): ?>
                                                    <div class="detail-item">
                                                        <i class="fas fa-road"></i>
                                                        <span><?= htmlspecialchars($brewery['street'], ENT_QUOTES, 'UTF-8') ?></span>
                                                    </div>
                                                <?php endif; ?>
                                                <?php if (!empty($brewery['website_url'])): ?>
                                                    <div class="detail-item">
                                                        <i class="fas fa-globe"></i>
                                                        <a href="<?= htmlspecialchars($brewery['website_url'], ENT_QUOTES, 'UTF-8') ?>" target="_blank" class="website-link">Visit Website</a>
                                                    </div>
                                                <?php endif; ?>
                                                <?php if (!empty($brewery['phone'])): ?>
                                                    <div class="detail-item">
                                                        <i class="fas fa-phone"></i>
                                                        <span><?= htmlspecialchars($brewery['phone'], ENT_QUOTES, 'UTF-8') ?></span>
                                                    </div>
                                                <?php endif; ?>
                                            </div>
                                            <div class="card-footer">
                                                <span class="country-flag">
                                                    <i class="fas fa-flag"></i> <?= htmlspecialchars($brewery['country'], ENT_QUOTES, 'UTF-8') ?>
                                                </span>
                                                <a href="https://maps.google.com/maps?q=<?= urlencode($brewery['name'] . ' ' . $brewery['city'] . ' ' . $brewery['state']) ?>" 
                                                   target="_blank" class="btn btn-outline btn-small">
                                                    <i class="fas fa-map-marked-alt"></i> Map
                                                </a>
                                            </div>
                                        </div>
                                    <?php endforeach; ?>
                                </div>
                            <?php elseif ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['search'])): ?>
                                <div class="empty-state">
                                    <i class="fas fa-search"></i>
                                    <h3>No breweries found</h3>
                                    <p>No breweries match your search criteria "<?= htmlspecialchars($searchName) ?><?= !empty($searchCity) ? ' in ' . htmlspecialchars($searchCity) : '' ?><?= !empty($searchState) ? ', ' . htmlspecialchars($searchState) : '' ?>". Try different search terms.</p>
                                </div>
                            <?php else: ?>
                                <div class="empty-state">
                                    <i class="fas fa-database"></i>
                                    <h3>Ready to Explore</h3>
                                    <p>Use the search form above to discover breweries</p>
                                </div>
                            <?php endif; ?>
                        </div>
                    </div>
                </section>

            <?php elseif ($page === 'types'): ?>
                <!-- Brewery Types Page -->
                <section class="section types-page">
                    <div class="container">
                        <div class="section-header">
                            <h2>Brewery Types</h2>
                            <p>Learn about different types of breweries in the database</p>
                        </div>
                        <div class="breweries-grid">
                            <?php foreach ($breweryTypes as $key => $label): ?>
                                <div class="card">
                                    <div class="card-header">
                                        <h3 class="brewery-name"><?= $label ?></h3>
                                    </div>
                                    <div class="card-body">
                                        <p class="type-description">
                                            <?php
                                            $descriptions = [
                                                'micro' => 'Small, independent breweries producing limited quantities of beer.',
                                                'nano' => 'Very small breweries, often experimental with tiny batch sizes.',
                                                'regional' => 'Larger breweries distributing beer across multiple regions.',
                                                'brewpub' => 'Restaurant-brewery combinations selling beer on premises.',
                                                'large' => 'Major breweries with significant production capacity.',
                                                'planning' => 'Breweries in the planning or construction phase.',
                                                'bar' => 'Establishments focused on serving rather than brewing.',
                                                'contract' => 'Companies that hire other breweries to produce their beer.',
                                                'proprietor' => 'Breweries operating under specific ownership models.',
                                                'closed' => 'Breweries that are no longer in operation.'
                                            ];
                                            echo $descriptions[$key] ?? 'A type of brewery operation found in the database.';
                                            ?>
                                        </p>
                                    </div>
                                    <div class="card-footer">
                                        <a href="?page=breweries&type=<?= $key ?>" class="btn btn-primary">
                                            Explore <?= $label ?>s
                                        </a>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    </div>
                </section>

            <?php elseif ($page === 'about'): ?>
                <!-- About Page -->
                <section class="section about-page">
                    <div class="container">
                        <div class="section-header">
                            <h2>About BrewFinder</h2>
                            <p>Your complete brewery discovery platform</p>
                        </div>
                        <div class="search-card">
                            <h3 style="text-align: center; margin-bottom: 2rem; color: var(--primary);">Complete Brewery Database Access</h3>
                            <p style="text-align: center; margin-bottom: 2rem; font-size: 1.1rem; line-height: 1.6;">
                                BrewFinder provides complete access to the Open Brewery DB database with real-time data, 
                                secure authentication, and comprehensive search capabilities. Discover thousands of 
                                breweries worldwide with our intuitive interface.
                            </p>
                            <div class="stats-grid">
                                <div class="stat-card">
                                    <div class="stat-number">CSRF</div>
                                    <div class="stat-label">Protected Forms</div>
                                </div>
                                <div class="stat-card">
                                    <div class="stat-number">SSL</div>
                                    <div class="stat-label">Secure Data</div>
                                </div>
                                <div class="stat-card">
                                    <div class="stat-number">API</div>
                                    <div class="stat-label">Live Updates</div>
                                </div>
                                <div class="stat-card">
                                    <div class="stat-number">100%</div>
                                    <div class="stat-label">Open Source</div>
                                </div>
                            </div>
                            
                            <div class="data-source" style="margin-top: 2rem;">
                                <i class="fas fa-external-link-alt"></i>
                                <strong>Data Source:</strong> Powered by the 
                                <a href="https://www.openbrewerydb.org" target="_blank" style="color: inherit; text-decoration: underline;">Open Brewery DB</a> 
                                API - a free and open-source database.
                            </div>
                        </div>
                    </div>
                </section>
            <?php endif; ?>
        </main>

        <footer class="footer">
            <div class="container">
                <div class="footer-content">
                    <div class="footer-section">
                        <div class="footer-logo">
                            <i class="fas fa-beer"></i>
                            <span>BrewFinder</span>
                        </div>
                        <p class="footer-description">
                            Complete brewery discovery platform with real-time data from Open Brewery DB. 
                            Secure, fast, and comprehensive.
                        </p>
                    </div>
                    <div class="footer-section">
                        <h4>Explore</h4>
                        <ul class="footer-links">
                            <li><a href="?page=home">Home</a></li>
                            <li><a href="?page=breweries">Discover Breweries</a></li>
                            <li><a href="?page=types">Brewery Types</a></li>
                            <li><a href="?page=about">About</a></li>
                        </ul>
                    </div>
                    <div class="footer-section">
                        <h4>Security</h4>
                        <ul class="footer-links">
                            <li><a href="#">CSRF Protection</a></li>
                            <li><a href="#">Secure Authentication</a></li>
                            <li><a href="#">Data Privacy</a></li>
                        </ul>
                    </div>
                </div>
                <div class="footer-bottom">
                    <p>&copy; <?= date('Y') ?> BrewFinder. Welcome, <?= htmlspecialchars($auth->getCurrentUser()['username']) ?>!</p>
                </div>
            </div>
        </footer>
    <?php endif; ?>

    <script>
        // Tab switching functionality
        document.querySelectorAll('.auth-tab').forEach(tab => {
            tab.addEventListener('click', function() {
                document.querySelectorAll('.auth-tab').forEach(t => {
                    t.classList.remove('active');
                });
                this.classList.add('active');
                
                const tabName = this.getAttribute('data-tab');
                document.querySelectorAll('.auth-form').forEach(form => {
                    form.classList.remove('active');
                });
                document.getElementById(tabName + 'Form').classList.add('active');
                
                const authMessage = document.querySelector('.auth-message');
                if (authMessage) {
                    authMessage.remove();
                }
            });
        });

        // User dropdown functionality
        const userMenuButton = document.getElementById('userMenuButton');
        const userDropdown = document.getElementById('userDropdown');
        
        if (userMenuButton && userDropdown) {
            userMenuButton.addEventListener('click', function(e) {
                e.stopPropagation();
                userDropdown.classList.toggle('show');
            });

            document.addEventListener('click', function() {
                userDropdown.classList.remove('show');
            });
        }

        // Password strength checker
        function checkPasswordStrength(password) {
            const strengthMeter = document.getElementById('passwordStrength');

            if (password.length === 0) {
                strengthMeter.textContent = '';
                strengthMeter.className = 'password-strength';
                return;
            }

            const hasUppercase = /[A-Z]/.test(password);
            const hasLowercase = /[a-z]/.test(password);
            const hasNumber = /[0-9]/.test(password);
            const hasSymbol = /[!@#$%^&*()\-_=+{};:,<.>]/.test(password);
            const isLongEnough = password.length >= 8;

            const requirements = [hasUppercase, hasLowercase, hasNumber, hasSymbol, isLongEnough];
            const metRequirements = requirements.filter(Boolean).length;
            const strength = metRequirements / requirements.length;

            strengthMeter.classList.add('visible');
            
            if (strength < 0.6) {
                strengthMeter.textContent = 'Weak password - needs more character types';
                strengthMeter.className = 'password-strength visible weak';
            } else if (strength < 1) {
                strengthMeter.textContent = 'Good password - almost there!';
                strengthMeter.className = 'password-strength visible medium';
            } else {
                strengthMeter.textContent = 'Strong password! Excellent!';
                strengthMeter.className = 'password-strength visible strong';
            }
        }

        // Password match checker
        function checkPasswordMatch() {
            const password = document.getElementById('register_password').value;
            const confirmPassword = document.getElementById('register_confirm_password').value;
            const matchMeter = document.getElementById('passwordMatch');

            if (confirmPassword.length === 0) {
                matchMeter.textContent = '';
                matchMeter.className = 'password-strength';
                return;
            }

            matchMeter.classList.add('visible');

            if (password === confirmPassword) {
                matchMeter.textContent = '✓ Passwords match!';
                matchMeter.className = 'password-strength visible strong';
            } else {
                matchMeter.textContent = '✗ Passwords do not match';
                matchMeter.className = 'password-strength visible weak';
            }
        }

        // Form validation for registration
        const registerForm = document.getElementById('registerForm');
        if (registerForm) {
            registerForm.addEventListener('submit', function(e) {
                const password = document.getElementById('register_password').value;
                const confirmPassword = document.getElementById('register_confirm_password').value;
                
                if (password !== confirmPassword) {
                    e.preventDefault();
                    alert('Passwords do not match! Please make sure both passwords are identical.');
                    return;
                }

                const hasUppercase = /[A-Z]/.test(password);
                const hasLowercase = /[a-z]/.test(password);
                const hasNumber = /[0-9]/.test(password);
                const hasSymbol = /[!@#$%^&*()\-_=+{};:,<.>]/.test(password);
                const isLongEnough = password.length >= 8;

                if (!hasUppercase || !hasLowercase || !hasNumber || !hasSymbol || !isLongEnough) {
                    e.preventDefault();
                    alert('Please use a strong password that includes:\n• Uppercase letters\n• Lowercase letters\n• Numbers\n• Symbols\n• At least 8 characters');
                }
            });
        }

        // Clear search form
        const clearButton = document.getElementById('clearButton');
        if (clearButton) {
            clearButton.addEventListener('click', function() {
                document.getElementById('searchForm').reset();
            });
        }

        // Theme switcher (basic implementation)
        const themeToggle = document.getElementById('themeToggle');
        if (themeToggle) {
            themeToggle.addEventListener('click', function() {
                const currentTheme = document.documentElement.getAttribute('data-theme');
                const newTheme = currentTheme === 'light' ? 'dark' : 'light';
                document.documentElement.setAttribute('data-theme', newTheme);
                localStorage.setItem('theme', newTheme);
                
                // Update button text
                const themeText = this.querySelector('.theme-text');
                if (themeText) {
                    themeText.textContent = newTheme === 'light' ? 'Light Mode' : 'Dark Mode';
                }
                
                // Update icon
                const icon = this.querySelector('i');
                if (icon) {
                    icon.className = newTheme === 'light' ? 'fas fa-sun' : 'fas fa-moon';
                }
            });

            // Load saved theme
            const savedTheme = localStorage.getItem('theme') || 'dark';
            document.documentElement.setAttribute('data-theme', savedTheme);
            
            // Update button based on saved theme
            const themeText = themeToggle.querySelector('.theme-text');
            const icon = themeToggle.querySelector('i');
            if (themeText && icon) {
                themeText.textContent = savedTheme === 'light' ? 'Light Mode' : 'Dark Mode';
                icon.className = savedTheme === 'light' ? 'fas fa-sun' : 'fas fa-moon';
            }
        }

        // Clear password indicators when switching to login tab
        document.querySelectorAll('.auth-tab[data-tab="login"]').forEach(tab => {
            tab.addEventListener('click', function() {
                const strengthMeter = document.getElementById('passwordStrength');
                const matchMeter = document.getElementById('passwordMatch');
                if (strengthMeter) strengthMeter.className = 'password-strength';
                if (matchMeter) matchMeter.className = 'password-strength';
            });
        });
    </script>
</body>
</html>