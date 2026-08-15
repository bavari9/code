<?php
// FIXED METHOD: Lower threshold + gentler enhancement + better templates
error_reporting(E_ALL);
ini_set('display_errors', 1);
ini_set('memory_limit', '512M');
ini_set('max_execution_time', 30);


header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');

$pass_url = "https://www.eurowebtv.cc/pass";
$auth_url = "https://www.eurowebtv.cc/auth";

$tmp_dir = '/dev/shm';
if (!is_dir($tmp_dir) || !is_writable($tmp_dir)) {
    $tmp_dir = sys_get_temp_dir();
}

$session_id = uniqid('', true);
$cookie_file = $tmp_dir . '/eurowebtv_cookie_' . $session_id . '.txt';
$tmp_img_path = $tmp_dir . '/temp_pass_' . $session_id . '.png';

// 1. Fetch /pass
$ch = curl_init();
curl_setopt_array($ch, [
    CURLOPT_URL => $pass_url,
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_FOLLOWLOCATION => true,
    CURLOPT_SSL_VERIFYPEER => false,
    CURLOPT_SSL_VERIFYHOST => false,
    CURLOPT_COOKIEJAR => $cookie_file,
    CURLOPT_COOKIEFILE => $cookie_file,
    CURLOPT_USERAGENT => "Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36",
    CURLOPT_HTTPHEADER => ["Cache-Control: no-cache", "Pragma: no-cache"],
    CURLOPT_TIMEOUT => 15,
    CURLOPT_CONNECTTIMEOUT => 10,
    CURLOPT_ENCODING => 'gzip,deflate',
]);

$html = curl_exec($ch);
if ($html === false) {
    echo json_encode(["error" => "Failed to fetch pass page: " . curl_error($ch)]);
    curl_close($ch);
    @unlink($cookie_file);
    exit;
}
curl_close($ch);

// 2. Extract base64 image
preg_match('/src="data:image\/png;base64,([^"]+)"/', $html, $matches);
if (!isset($matches[1])) {
    echo json_encode(["error" => "Base64 image string not found"]);
    @unlink($cookie_file);
    exit;
}

$base64_data = $matches[1];
$img_data = base64_decode($base64_data);
file_put_contents($tmp_img_path, $img_data);

// 3. METHOD 2: Convert to black/white with LOWER threshold
function convertMethod2($image_path) {
    $img = imagecreatefrompng($image_path);
    if (!$img) return false;
    
    $width = imagesx($img);
    $height = imagesy($img);
    
    // Find background color
    $color_counts = [];
    for ($y = 0; $y < $height; $y += 2) {
        for ($x = 0; $x < $width; $x += 2) {
            $rgb = imagecolorat($img, $x, $y);
            $r = ($rgb >> 16) & 0xFF;
            $g = ($rgb >> 8) & 0xFF;
            $b = $rgb & 0xFF;
            $gray = ($r + $g + $b) / 3;
            $key = round($gray / 5) * 5;
            if (!isset($color_counts[$key])) $color_counts[$key] = 0;
            $color_counts[$key]++;
        }
    }
    
    arsort($color_counts);
    $bg_gray = key($color_counts);
    
    // FIXED: Lower threshold from +25 to +15 to preserve thin lines
    $threshold_value = $bg_gray + 15;
    
    $new_img = imagecreatetruecolor($width, $height);
    imagefill($new_img, 0, 0, imagecolorallocate($new_img, 0, 0, 0));
    
    for ($y = 0; $y < $height; $y++) {
        for ($x = 0; $x < $width; $x++) {
            $rgb = imagecolorat($img, $x, $y);
            $r = ($rgb >> 16) & 0xFF;
            $g = ($rgb >> 8) & 0xFF;
            $b = $rgb & 0xFF;
            $gray = ($r + $g + $b) / 3;
            
            // FIXED: More lenient white detection
            $is_white = ($r > 150 && $g > 150 && $b > 150);
            
            if ($gray > $threshold_value || $is_white) {
                $new_color = imagecolorallocate($new_img, 255, 255, 255);
                imagesetpixel($new_img, $x, $y, $new_color);
            }
        }
    }
    
    imagepng($new_img, $image_path);
    imagedestroy($img);
    imagedestroy($new_img);
    return true;
}

// 4. ENHANCE IMAGE - Gentler contrast
function enhanceImage($image_path) {
    $img = imagecreatefrompng($image_path);
    if (!$img) return false;
    
    $width = imagesx($img);
    $height = imagesy($img);
    
    $new_img = imagecreatetruecolor($width, $height);
    
    for ($y = 0; $y < $height; $y++) {
        for ($x = 0; $x < $width; $x++) {
            $rgb = imagecolorat($img, $x, $y);
            $r = ($rgb >> 16) & 0xFF;
            $g = ($rgb >> 8) & 0xFF;
            $b = $rgb & 0xFF;
            
            // FIXED: Gentler contrast enhancement
            $r = ($r > 127) ? min(255, 127 + ($r - 127) * 1.8) : max(0, $r * 0.7);
            $g = ($g > 127) ? min(255, 127 + ($g - 127) * 1.8) : max(0, $g * 0.7);
            $b = ($b > 127) ? min(255, 127 + ($b - 127) * 1.8) : max(0, $b * 0.7);
            
            $new_color = imagecolorallocate($new_img, $r, $g, $b);
            imagesetpixel($new_img, $x, $y, $new_color);
        }
    }
    
    imagepng($new_img, $image_path);
    imagedestroy($img);
    imagedestroy($new_img);
    return true;
}

// 5. EXTRACT NUMBERS
function extractNumbers($image_path) {
    $img = imagecreatefrompng($image_path);
    if (!$img) return null;
    
    $width = imagesx($img);
    $height = imagesy($img);
    
    // Get binary pixels
    $pixels = [];
    for ($y = 0; $y < $height; $y++) {
        for ($x = 0; $x < $width; $x++) {
            $rgb = imagecolorat($img, $x, $y);
            $r = ($rgb >> 16) & 0xFF;
            $pixels[$y][$x] = ($r > 128) ? 1 : 0;
        }
    }
    
    // Find text rows
    $row_sums = [];
    for ($y = 0; $y < $height; $y++) {
        $row_sums[$y] = array_sum($pixels[$y]);
    }
    
    $lines = [];
    $in_line = false;
    $line_start = 0;
    $min_pixels_per_row = 3;
    
    for ($y = 0; $y < $height; $y++) {
        if ($row_sums[$y] > $min_pixels_per_row && !$in_line) {
            $in_line = true;
            $line_start = $y;
        } elseif ($row_sums[$y] <= $min_pixels_per_row && $in_line) {
            $in_line = false;
            if (($y - $line_start) > 5) {
                $lines[] = ['start' => $line_start, 'end' => $y];
            }
        }
    }
    if ($in_line && ($height - $line_start) > 5) {
        $lines[] = ['start' => $line_start, 'end' => $height];
    }
    
    if (empty($lines)) {
        imagedestroy($img);
        return null;
    }
    
    $number_line = $lines[count($lines) - 1];
    $num_start_y = $number_line['start'];
    $num_end_y = $number_line['end'];
    $num_height = $num_end_y - $num_start_y;
    
    $min_x = $width;
    $max_x = 0;
    for ($y = $num_start_y; $y < $num_end_y; $y++) {
        for ($x = 0; $x < $width; $x++) {
            if ($pixels[$y][$x] == 1) {
                if ($x < $min_x) $min_x = $x;
                if ($x > $max_x) $max_x = $x;
            }
        }
    }
    
    if ($max_x <= $min_x) {
        imagedestroy($img);
        return null;
    }
    
    $min_x = max(0, $min_x - 2);
    $max_x = min($width - 1, $max_x + 2);
    
    $col_sums = array_fill(0, $width, 0);
    for ($x = $min_x; $x <= $max_x; $x++) {
        for ($y = $num_start_y; $y < $num_end_y; $y++) {
            $col_sums[$x] += $pixels[$y][$x];
        }
    }
    
    $digits = [];
    $in_digit = false;
    $digit_start = 0;
    $gap_threshold = $num_height * 0.1;
    
    for ($x = $min_x; $x <= $max_x; $x++) {
        if ($col_sums[$x] > $gap_threshold && !$in_digit) {
            $in_digit = true;
            $digit_start = $x;
        } elseif ($col_sums[$x] <= $gap_threshold && $in_digit) {
            $in_digit = false;
            if (($x - $digit_start) > 3) {
                $digits[] = ['start' => $digit_start, 'end' => $x];
            }
        }
    }
    if ($in_digit && ($max_x - $digit_start) > 3) {
        $digits[] = ['start' => $digit_start, 'end' => $max_x + 1];
    }
    
    // Try to split at gaps if not 8 digits
    if (count($digits) != 8) {
        $max_gap = 0;
        $gap_pos = -1;
        for ($x = $min_x + 5; $x < $max_x - 5; $x++) {
            if ($col_sums[$x] == 0) {
                $gap = 1;
                while ($x + $gap < $max_x && isset($col_sums[$x + $gap]) && $col_sums[$x + $gap] == 0) $gap++;
                if ($gap > $max_gap && $gap > 2) {
                    $max_gap = $gap;
                    $gap_pos = $x;
                }
                $x += $gap;
            }
        }
        
        if ($gap_pos > 0) {
            $digits = [];
            $temp = [];
            $in = false;
            $start = 0;
            for ($x = $min_x; $x < $gap_pos; $x++) {
                if (isset($col_sums[$x]) && $col_sums[$x] > $gap_threshold && !$in) {
                    $in = true;
                    $start = $x;
                } elseif (isset($col_sums[$x]) && $col_sums[$x] <= $gap_threshold && $in) {
                    $in = false;
                    if (($x - $start) > 3) $temp[] = ['start' => $start, 'end' => $x];
                }
            }
            if ($in) $temp[] = ['start' => $start, 'end' => $gap_pos];
            $digits = array_merge($digits, $temp);
            
            $temp = [];
            $in = false;
            $start = 0;
            for ($x = $gap_pos + 1; $x <= $max_x; $x++) {
                if (isset($col_sums[$x]) && $col_sums[$x] > $gap_threshold && !$in) {
                    $in = true;
                    $start = $x;
                } elseif (isset($col_sums[$x]) && $col_sums[$x] <= $gap_threshold && $in) {
                    $in = false;
                    if (($x - $start) > 3) $temp[] = ['start' => $start, 'end' => $x];
                }
            }
            if ($in) $temp[] = ['start' => $start, 'end' => $max_x + 1];
            $digits = array_merge($digits, $temp);
        }
    }
    
    if (count($digits) > 8) {
        $digits = array_slice($digits, 0, 8);
    }
    
    if (count($digits) < 6) {
        imagedestroy($img);
        return null;
    }
    
    $number = '';
    foreach ($digits as $idx => $digit_bounds) {
        $digit_width = $digit_bounds['end'] - $digit_bounds['start'];
        $digit_height = $num_height;
        
        if ($digit_width < 2 || $digit_height < 2) {
            $number .= '?';
            continue;
        }
        
        $grid = [];
        for ($gy = 0; $gy < 7; $gy++) {
            for ($gx = 0; $gx < 5; $gx++) {
                $sum = 0;
                $count = 0;
                $start_x = $digit_bounds['start'] + ($gx * $digit_width) / 5;
                $end_x = $digit_bounds['start'] + (($gx + 1) * $digit_width) / 5;
                $start_y = $num_start_y + ($gy * $num_height) / 7;
                $end_y = $num_start_y + (($gy + 1) * $num_height) / 7;
                
                for ($py = (int)$start_y; $py < (int)$end_y && $py < $height; $py++) {
                    for ($px = (int)$start_x; $px < (int)$end_x && $px < $width; $px++) {
                        if (isset($pixels[$py][$px])) {
                            $sum += $pixels[$py][$px];
                            $count++;
                        }
                    }
                }
                // FIXED: Lower threshold from 0.3 to 0.25
                $grid[$gy][$gx] = ($count > 0 && $sum / $count > 0.25) ? 1 : 0;
            }
        }
        
        $digit = matchDigit($grid);
        $number .= $digit;
    }
    
    imagedestroy($img);
    return $number;
}

function matchDigit($grid) {
    $templates = [
        '0' => [
            [0,1,1,1,0],
            [1,0,0,0,1],
            [1,0,0,0,1],
            [1,0,0,0,1],
            [1,0,0,0,1],
            [1,0,0,0,1],
            [0,1,1,1,0]
        ],
        '1' => [
            [0,0,1,0,0],
            [0,1,1,0,0],
            [0,0,1,0,0],
            [0,0,1,0,0],
            [0,0,1,0,0],
            [0,0,1,0,0],
            [0,1,1,1,0]
        ],
        '1_alt' => [
            [0,0,0,1,0],
            [0,0,1,1,0],
            [0,0,0,1,0],
            [0,0,0,1,0],
            [0,0,0,1,0],
            [0,0,0,1,0],
            [0,0,1,1,0]
        ],
        '2' => [
            [0,1,1,1,0],
            [1,0,0,0,1],
            [0,0,0,0,1],
            [0,0,0,1,0],
            [0,0,1,0,0],
            [0,1,0,0,0],
            [1,1,1,1,1]
        ],
        '3' => [
            [0,1,1,1,0],
            [1,0,0,0,1],
            [0,0,0,0,1],
            [0,0,1,1,0],
            [0,0,0,0,1],
            [1,0,0,0,1],
            [0,1,1,1,0]
        ],
        '4' => [
            [0,0,0,1,0],
            [0,0,1,1,0],
            [0,1,0,1,0],
            [1,0,0,1,0],
            [1,1,1,1,1],
            [0,0,0,1,0],
            [0,0,0,1,0]
        ],
        '5' => [
            [1,1,1,1,1],
            [1,0,0,0,0],
            [1,0,0,0,0],
            [1,1,1,1,0],
            [0,0,0,0,1],
            [0,0,0,0,1],
            [1,1,1,1,0]
        ],
        '6' => [
            [0,1,1,1,0],
            [1,0,0,0,0],
            [1,0,0,0,0],
            [1,1,1,1,0],
            [1,0,0,0,1],
            [1,0,0,0,1],
            [0,1,1,1,0]
        ],
        '7' => [
            [1,1,1,1,0],
            [0,0,0,0,1],
            [0,0,0,1,0],
            [0,0,1,0,0],
            [0,0,1,0,0],
            [0,0,1,0,0],
            [0,0,1,0,0]
        ],
        '8' => [
            [0,1,1,1,0],
            [1,0,0,0,1],
            [1,0,0,0,1],
            [0,1,1,1,0],
            [1,0,0,0,1],
            [1,0,0,0,1],
            [0,1,1,1,0]
        ],
        '9' => [
            [0,1,1,1,0],
            [1,0,0,0,1],
            [1,0,0,0,1],
            [0,1,1,1,1],
            [0,0,0,0,1],
            [0,0,0,0,1],
            [0,1,1,1,0]
        ]
    ];
    
    $best_digit = '?';
    $best_score = PHP_INT_MAX;
    $all_scores = [];
    
    foreach ($templates as $digit => $template) {
        $diff = 0;
        for ($y = 0; $y < 7; $y++) {
            for ($x = 0; $x < 5; $x++) {
                if ($grid[$y][$x] != $template[$y][$x]) {
                    $diff++;
                }
            }
        }
        $all_scores[$digit] = $diff;
        if ($diff < $best_score) {
            $best_score = $diff;
            $best_digit = $digit;
        }
    }
    
    // FIXED: Smart verification for digit "1"
    if ($best_digit == '1' || $best_digit == '1_alt') {
        // Check vertical continuity in center column
        $vertical_sum = 0;
        for ($y = 1; $y < 6; $y++) {
            $vertical_sum += $grid[$y][2];
        }
        if ($vertical_sum >= 4) return '1';
        
        // Check right column for right-aligned 1
        $right_sum = 0;
        for ($y = 1; $y < 6; $y++) {
            $right_sum += $grid[$y][3];
        }
        if ($right_sum >= 4) return '1';
    }
    
    // FIXED: Verify digit "8" has two loops
    if ($best_digit == '8') {
        $top_loop = 0;
        $bottom_loop = 0;
        for ($x = 1; $x < 4; $x++) {
            $top_loop += $grid[1][$x] + $grid[2][$x];
            $bottom_loop += $grid[4][$x] + $grid[5][$x];
        }
        if ($top_loop >= 3 && $bottom_loop >= 3) return '8';
    }
    
    // Special handling for 1 vs 7
    if ($best_digit == '1' && $best_score > 3) {
        if (isset($all_scores['7']) && $all_scores['7'] < $best_score) {
            return '7';
        }
    }
    
    // Special handling for 5 and 9
    if ($best_digit == '5' && $best_score > 4) {
        if (isset($all_scores['9']) && $all_scores['9'] < $best_score) {
            return '9';
        }
    }
    
    if ($best_digit == '9' && $best_score > 4) {
        if (isset($all_scores['5']) && $all_scores['5'] < $best_score) {
            return '5';
        }
    }
    
    return ($best_score <= 10) ? str_replace('_alt', '', $best_digit) : '?';
}

// 6. Process with Method 2
convertMethod2($tmp_img_path);
enhanceImage($tmp_img_path);


// Extract numbers
$number = extractNumbers($tmp_img_path);

// Clean up
@unlink($tmp_img_path);

if (!$number || strlen($number) != 8 || strpos($number, '?') !== false) {
    echo json_encode([
        "error" => "Failed to extract number",
        "extracted" => $number,
        "processed_image" => $processed_path
    ]);
    @unlink($cookie_file);
    exit;
}

// 7. Send to auth
$post_data = http_build_query(['pass' => $number]);

$ch = curl_init();
curl_setopt_array($ch, [
    CURLOPT_URL => $auth_url,
    CURLOPT_POST => true,
    CURLOPT_POSTFIELDS => $post_data,
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_HTTPHEADER => [
        "Content-Type: application/x-www-form-urlencoded",
        "Origin: https://www.eurowebtv.cc",
        "Referer: https://www.eurowebtv.cc/pass",
        "X-Requested-With: XMLHttpRequest",
        "Cache-Control: no-cache",
        "Pragma: no-cache",
        "Accept: */*",
        "Accept-Encoding: gzip,deflate",
    ],
    CURLOPT_COOKIEFILE => $cookie_file,
    CURLOPT_COOKIEJAR => $cookie_file,
    CURLOPT_TIMEOUT => 15,
    CURLOPT_ENCODING => 'gzip,deflate',
]);

$auth_response = curl_exec($ch);
$http_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
curl_close($ch);

// Clean up cookie file
@unlink($cookie_file);

// Parse response
$lines = explode("\n", trim($auth_response));
$parsed_status = $lines[0] ?? '';
$parsed_token = $lines[1] ?? '';
$parsed_code = $lines[2] ?? '';
$parsed_extra = $lines[3] ?? '';

// Build result
$result = [
    "extracted_number" => $number,
    "parsed_data" => [
        "status" => $parsed_status,
        "token" => $parsed_token,
        "code" => $parsed_code,
        "extra" => $parsed_extra
    ]
];

file_put_contents(__DIR__ . '/current_pass.json', json_encode($result, JSON_PRETTY_PRINT) . PHP_EOL);
echo json_encode($result, JSON_PRETTY_PRINT);
?>
