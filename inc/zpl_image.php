<?php
/**
 * Image to ZPL Hex Converter
 * Converts PNG/JPG images to monochrome Zebra ^GFA (Graphic Field) or ~DG (Download Graphic) format.
 */

function wcc_image_to_zpl_hex($filePath, $maxWidth = 400) {
    if (!file_exists($filePath)) {
        throw new Exception("File not found");
    }

    $mime = mime_content_type($filePath);
    if ($mime === 'image/jpeg') {
        $img = imagecreatefromjpeg($filePath);
    } elseif ($mime === 'image/png') {
        $img = imagecreatefrompng($filePath);
    } else {
        throw new Exception("Unsupported image type: $mime");
    }

    if (!$img) {
        throw new Exception("Could not read image file");
    }

    $origW = imagesx($img);
    $origH = imagesy($img);

    // Resize if too wide
    if ($origW > $maxWidth) {
        $w = $maxWidth;
        $h = (int)($origH * ($maxWidth / $origW));
        $resized = imagecreatetruecolor($w, $h);
        // fill with white background for transparent pngs
        $white = imagecolorallocate($resized, 255, 255, 255);
        imagefill($resized, 0, 0, $white);
        imagecopyresampled($resized, $img, 0, 0, 0, 0, $w, $h, $origW, $origH);
        imagedestroy($img);
        $img = $resized;
    } else {
        $w = $origW;
        $h = $origH;
        // ensure white background
        $bg = imagecreatetruecolor($w, $h);
        $white = imagecolorallocate($bg, 255, 255, 255);
        imagefill($bg, 0, 0, $white);
        imagecopy($bg, $img, 0, 0, 0, 0, $w, $h);
        imagedestroy($img);
        $img = $bg;
    }

    // Convert to monochrome 1-bit bitmap
    $bytesPerRow = (int)ceil($w / 8.0);
    $totalBytes = $bytesPerRow * $h;
    
    $hexString = '';
    
    for ($y = 0; $y < $h; $y++) {
        $rowBits = '';
        for ($x = 0; $x < $w; $x++) {
            $rgb = imagecolorat($img, $x, $y);
            $r = ($rgb >> 16) & 0xFF;
            $g = ($rgb >> 8) & 0xFF;
            $b = $rgb & 0xFF;
            
            // Luminance threshold (standard 128)
            $luminance = ($r * 0.299) + ($g * 0.587) + ($b * 0.114);
            // In ZPL, 1 = Black (print), 0 = White (no print)
            $rowBits .= ($luminance < 128) ? '1' : '0';
        }
        
        // Pad row to multiple of 8 bits
        $padding = ($bytesPerRow * 8) - strlen($rowBits);
        if ($padding > 0) {
            $rowBits .= str_repeat('0', $padding);
        }
        
        // Convert binary string to hex
        $rowHex = '';
        for ($i = 0; $i < strlen($rowBits); $i += 8) {
            $byte = bindec(substr($rowBits, $i, 8));
            $rowHex .= sprintf("%02X", $byte);
        }
        $hexString .= $rowHex . "\n";
    }
    
    imagedestroy($img);
    
    // Remove newlines to get continuous hex block
    $cleanHex = str_replace("\n", "", $hexString);
    
    return [
        'width' => $w,
        'height' => $h,
        'bytesPerRow' => $bytesPerRow,
        'totalBytes' => $totalBytes,
        'hex' => $cleanHex
    ];
}
