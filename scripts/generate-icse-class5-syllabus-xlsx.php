<?php

/**
 * ICSE Class 5 Maths syllabus from textbook Contents (Themes 1–10, Ch 1–16).
 * Source photos: tests/WhatsApp Image 2026-11-23 at 8.17.48 / 8.18.02 / 8.18.14 AM.jpeg
 */

require __DIR__.'/../vendor/autoload.php';

use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

$dir = __DIR__.'/../samples/syllabus-import';
if (! is_dir($dir)) {
    mkdir($dir, 0755, true);
}

$headers = [
    'Chapter No.',
    'Main Topic (Chapter)',
    'Sub-Topic',
    'Key Concepts / Learning Outcomes',
    'Difficulty Level',
    'Approx. Periods',
    'Remarks',
];

$rows = [
    // Theme 1: Numbers — Ch 1
    ['1', 'Numbers', 'Counting Beyond 9,99,999', 'Read and write numbers beyond 9,99,999; extend counting to larger numbers', 'Easy', '2', 'Theme 1 · ICSE Class 5'],
    ['1', 'Numbers', 'Indian Place-Value Chart', 'Ones, tens, hundreds, thousands, lakhs, crores in the Indian system', 'Easy', '2', 'Theme 1 · ICSE Class 5'],
    ['1', 'Numbers', 'Place-Value of a Digit in a Number', 'Identify place value and face value of digits in large numbers', 'Easy', '2', 'Theme 1 · ICSE Class 5'],
    ['1', 'Numbers', 'Standard Form and Expanded Form', 'Write numbers in standard and expanded form', 'Easy', '2', 'Theme 1 · ICSE Class 5'],
    ['1', 'Numbers', 'Comparing and Ordering Numbers', 'Compare and arrange large numbers in ascending/descending order', 'Medium', '2', 'Theme 1 · ICSE Class 5'],
    ['1', 'Numbers', 'Forming the Greatest and the Smallest Numbers', 'Form greatest and smallest numbers from given digits', 'Medium', '2', 'Theme 1 · ICSE Class 5'],
    ['1', 'Numbers', 'Successors and Predecessors', 'Find successor and predecessor of large numbers', 'Easy', '1', 'Theme 1 · ICSE Class 5'],
    ['1', 'Numbers', 'International Place-Value Chart', 'Ones, tens, hundreds, thousands, millions, billions; compare with Indian system', 'Medium', '3', 'Theme 1 · ICSE Class 5'],
    ['1', 'Numbers', 'Rounding off Large Numbers', 'Round large numbers to nearest ten, hundred, thousand, etc.', 'Medium', '2', 'Theme 1 · ICSE Class 5'],

    // Ch 2
    ['2', 'Roman Numerals', 'Roman Numerals for Large Numbers', 'Write and read Roman numerals for large numbers using I, V, X, L, C, D, M', 'Medium', '3', 'Theme 1 · ICSE Class 5'],
    ['2', 'Roman Numerals', 'Operations on Roman Numerals', 'Add and subtract using Roman numerals', 'Medium', '2', 'Theme 1 · ICSE Class 5'],

    // Ch 3
    ['3', 'Fractions', 'Representing Division as Fractions', 'Express division as a fraction', 'Easy', '1', 'Theme 1 · ICSE Class 5'],
    ['3', 'Fractions', 'Types of Fractions', 'Proper, improper, mixed, like and unlike fractions', 'Easy', '2', 'Theme 1 · ICSE Class 5'],
    ['3', 'Fractions', 'Fractions in Lowest Terms', 'Reduce fractions to lowest terms using HCF', 'Medium', '2', 'Theme 1 · ICSE Class 5'],
    ['3', 'Fractions', 'Comparison of Fractions', 'Compare like and unlike fractions', 'Medium', '2', 'Theme 1 · ICSE Class 5'],
    ['3', 'Fractions', 'Comparing Mixed Fractions', 'Compare mixed numbers', 'Medium', '2', 'Theme 1 · ICSE Class 5'],
    ['3', 'Fractions', 'Addition of Unlike Fractions', 'Add fractions with different denominators', 'Hard', '2', 'Theme 1 · ICSE Class 5'],
    ['3', 'Fractions', 'Addition of Mixed Fractions', 'Add mixed numbers', 'Hard', '2', 'Theme 1 · ICSE Class 5'],
    ['3', 'Fractions', 'Subtraction of Fractions', 'Subtract like fractions', 'Medium', '1', 'Theme 1 · ICSE Class 5'],
    ['3', 'Fractions', 'Subtraction of Unlike Fractions', 'Subtract fractions with different denominators', 'Hard', '2', 'Theme 1 · ICSE Class 5'],
    ['3', 'Fractions', 'Multiplication of Fractions', 'Multiply fractions by whole numbers and by fractions', 'Hard', '2', 'Theme 1 · ICSE Class 5'],
    ['3', 'Fractions', 'Fraction of a Fraction', 'Find a fraction of a fraction (of operator)', 'Hard', '2', 'Theme 1 · ICSE Class 5'],
    ['3', 'Fractions', 'Reciprocal of a Fraction', 'Find reciprocal of a given fraction', 'Medium', '1', 'Theme 1 · ICSE Class 5'],
    ['3', 'Fractions', 'Division in Terms of Reciprocal', 'Divide fractions using reciprocal (multiply by inverse)', 'Hard', '2', 'Theme 1 · ICSE Class 5'],

    // Theme 2: Number Operations — Ch 4
    ['4', 'Operations on Large Numbers', 'Addition', 'Add large numbers; properties of addition', 'Easy', '2', 'Theme 2 · ICSE Class 5'],
    ['4', 'Operations on Large Numbers', 'Subtraction', 'Subtract large numbers; properties of subtraction', 'Easy', '2', 'Theme 2 · ICSE Class 5'],
    ['4', 'Operations on Large Numbers', 'Multiplication', 'Multiply large numbers', 'Medium', '2', 'Theme 2 · ICSE Class 5'],
    ['4', 'Operations on Large Numbers', 'Multiplication by Ten, Hundred and Thousand', 'Multiply by 10, 100, 1000 and multiples of these', 'Medium', '3', 'Theme 2 · ICSE Class 5'],
    ['4', 'Operations on Large Numbers', 'Division', 'Divide large numbers', 'Medium', '2', 'Theme 2 · ICSE Class 5'],
    ['4', 'Operations on Large Numbers', 'Properties of Division', 'Apply properties of division', 'Medium', '1', 'Theme 2 · ICSE Class 5'],
    ['4', 'Operations on Large Numbers', 'Division by Numerals Ending with Zeroes', 'Divide by numbers ending with zeroes', 'Medium', '2', 'Theme 2 · ICSE Class 5'],
    ['4', 'Operations on Large Numbers', 'Simplification', 'Simplify using BODMAS / order of operations', 'Hard', '2', 'Theme 2 · ICSE Class 5'],
    ['4', 'Operations on Large Numbers', 'Estimation in Operations on Numbers', 'Estimate sums, differences, products and quotients', 'Medium', '2', 'Theme 2 · ICSE Class 5'],

    // Theme 3: Fraction and Decimals — Ch 5
    ['5', 'Decimals', 'Decimals as Tenths', 'Understand tenths place; represent tenths', 'Easy', '1', 'Theme 3 · ICSE Class 5'],
    ['5', 'Decimals', 'Hundredths', 'Understand hundredths place', 'Easy', '1', 'Theme 3 · ICSE Class 5'],
    ['5', 'Decimals', 'Thousandths', 'Understand thousandths place', 'Easy', '1', 'Theme 3 · ICSE Class 5'],
    ['5', 'Decimals', 'Conversion of Fractions into Decimals', 'Convert fractions to decimal numbers', 'Medium', '2', 'Theme 3 · ICSE Class 5'],
    ['5', 'Decimals', 'Expressing Decimal Numbers as Fractions', 'Convert decimals to fractions', 'Medium', '2', 'Theme 3 · ICSE Class 5'],
    ['5', 'Decimals', 'Expanded Form of Decimals', 'Write decimals in expanded form', 'Medium', '1', 'Theme 3 · ICSE Class 5'],
    ['5', 'Decimals', 'Equivalent Decimals', 'Identify and form equivalent decimals', 'Medium', '1', 'Theme 3 · ICSE Class 5'],
    ['5', 'Decimals', 'Like and Unlike Decimals', 'Distinguish like and unlike decimals', 'Easy', '1', 'Theme 3 · ICSE Class 5'],
    ['5', 'Decimals', 'Comparison of Decimals', 'Compare and order decimal numbers', 'Medium', '2', 'Theme 3 · ICSE Class 5'],
    ['5', 'Decimals', 'Addition and Subtraction of Decimal Numbers', 'Add and subtract decimals', 'Medium', '2', 'Theme 3 · ICSE Class 5'],
    ['5', 'Decimals', 'Multiplication of Decimal Numbers', 'Multiply decimals (introduction)', 'Hard', '1', 'Theme 3 · ICSE Class 5'],
    ['5', 'Decimals', 'Multiplication of a Decimal by a Whole Number', 'Multiply a decimal by a whole number', 'Medium', '1', 'Theme 3 · ICSE Class 5'],
    ['5', 'Decimals', 'Multiplication of Decimal Number by a Decimal Number', 'Multiply two decimal numbers', 'Hard', '2', 'Theme 3 · ICSE Class 5'],
    ['5', 'Decimals', 'Division of a Decimal Number by 10, 100 or 1000', 'Divide decimals by 10, 100, 1000 (place-value shift)', 'Medium', '1', 'Theme 3 · ICSE Class 5'],
    ['5', 'Decimals', 'Division of a Decimal Number by a Whole Number', 'Divide a decimal by a whole number', 'Hard', '2', 'Theme 3 · ICSE Class 5'],

    // Theme 4: Playing with Numbers — Ch 6
    ['6', 'Factors and Multiples', 'Divisibility', 'Divisibility rules for 2, 3, 4, 5, 6, 8, 9, 10, 11', 'Medium', '3', 'Theme 4 · ICSE Class 5'],
    ['6', 'Factors and Multiples', 'Prime Numbers', 'Identify prime numbers', 'Easy', '1', 'Theme 4 · ICSE Class 5'],
    ['6', 'Factors and Multiples', 'Composite Numbers', 'Identify composite numbers', 'Easy', '1', 'Theme 4 · ICSE Class 5'],
    ['6', 'Factors and Multiples', 'Twin Primes', 'Identify twin primes', 'Easy', '1', 'Theme 4 · ICSE Class 5'],
    ['6', 'Factors and Multiples', 'Co-Prime Numbers', 'Identify co-prime (relatively prime) numbers', 'Medium', '1', 'Theme 4 · ICSE Class 5'],
    ['6', 'Factors and Multiples', 'Highest Common Factor', 'Find HCF of two or more numbers', 'Medium', '2', 'Theme 4 · ICSE Class 5'],
    ['6', 'Factors and Multiples', 'Prime Factorisation', 'Express numbers as product of primes; factor trees', 'Medium', '2', 'Theme 4 · ICSE Class 5'],
    ['6', 'Factors and Multiples', 'HCF by Long Division Method', 'Find HCF using long division method', 'Hard', '2', 'Theme 4 · ICSE Class 5'],
    ['6', 'Factors and Multiples', 'Lowest Common Multiple', 'Find LCM of two or more numbers', 'Medium', '2', 'Theme 4 · ICSE Class 5'],
    ['6', 'Factors and Multiples', 'LCM by Prime Factorisation Method', 'Find LCM using prime factorisation', 'Hard', '2', 'Theme 4 · ICSE Class 5'],
    ['6', 'Factors and Multiples', 'LCM by Division Method', 'Find LCM using division method', 'Hard', '2', 'Theme 4 · ICSE Class 5'],
    ['6', 'Factors and Multiples', 'Relationship Between LCM and HCF of Two Numbers', 'Use LCM × HCF = product of two numbers', 'Hard', '2', 'Theme 4 · ICSE Class 5'],

    // Theme 5: Introduction to Negative Numbers — Ch 7
    ['7', 'Integers', 'Absolute Value of an Integer', 'Find absolute value of positive and negative integers', 'Easy', '2', 'Theme 5 · ICSE Class 5'],
    ['7', 'Integers', 'Comparison of Integers', 'Compare and order integers on the number line', 'Medium', '3', 'Theme 5 · ICSE Class 5'],
    ['7', 'Integers', 'Addition of Integers', 'Add integers using number line and rules of signs', 'Medium', '2', 'Theme 5 · ICSE Class 5'],
    ['7', 'Integers', 'Subtraction of Integers', 'Subtract integers; subtract as add the additive inverse', 'Hard', '3', 'Theme 5 · ICSE Class 5'],

    // Theme 6: Geometry — Ch 8
    ['8', 'Geometry', 'Angles', 'Identify rays, arms and vertex of an angle', 'Easy', '2', 'Theme 6 · ICSE Class 5'],
    ['8', 'Geometry', 'Measuring Angles', 'Measure angles in degrees using a protractor', 'Medium', '2', 'Theme 6 · ICSE Class 5'],
    ['8', 'Geometry', 'Types of Angles', 'Acute, right, obtuse, straight, reflex and complete angles', 'Easy', '2', 'Theme 6 · ICSE Class 5'],
    ['8', 'Geometry', 'Construction of an Angle using a Protractor', 'Draw an angle of a given measure with a protractor', 'Medium', '2', 'Theme 6 · ICSE Class 5'],
    ['8', 'Geometry', 'Triangles', 'Parts of a triangle; sides and angles', 'Easy', '2', 'Theme 6 · ICSE Class 5'],
    ['8', 'Geometry', 'Types of Triangles', 'Classify triangles by sides and by angles', 'Medium', '2', 'Theme 6 · ICSE Class 5'],

    // Ch 9
    ['9', 'Symmetry', 'Symmetry', 'Identify figures that have symmetry', 'Easy', '1', 'Theme 6 · ICSE Class 5'],
    ['9', 'Symmetry', 'Reflection Symmetry', 'Find lines of symmetry; mirror images', 'Medium', '2', 'Theme 6 · ICSE Class 5'],
    ['9', 'Symmetry', 'Rotational Symmetry', 'Identify order of rotational symmetry', 'Medium', '2', 'Theme 6 · ICSE Class 5'],
    ['9', 'Symmetry', 'Nets', 'Recognise nets of cubes and other solids', 'Medium', '2', 'Theme 6 · ICSE Class 5'],

    // Theme 7: Measurement — Ch 10
    ['10', 'Perimeter Area and Volume', 'Perimeter of a Rectangle and a Square', 'Find perimeter of rectangles and squares using formulae', 'Easy', '2', 'Theme 7 · ICSE Class 5'],
    ['10', 'Perimeter Area and Volume', 'Perimeter of a Triangle', 'Find perimeter of triangles', 'Easy', '1', 'Theme 7 · ICSE Class 5'],
    ['10', 'Perimeter Area and Volume', 'Area', 'Understand area as measure of surface; square units', 'Easy', '1', 'Theme 7 · ICSE Class 5'],
    ['10', 'Perimeter Area and Volume', 'Area of a Rectangle and a Square', 'Find area using length × breadth and side × side', 'Medium', '2', 'Theme 7 · ICSE Class 5'],
    ['10', 'Perimeter Area and Volume', 'Area of Combined Figures', 'Find area of figures made of rectangles and squares', 'Hard', '2', 'Theme 7 · ICSE Class 5'],
    ['10', 'Perimeter Area and Volume', 'Volume', 'Find volume of cubes and cuboids; cubic units', 'Hard', '3', 'Theme 7 · ICSE Class 5'],

    // Ch 11
    ['11', 'Money', 'Use of Decimal to Represent Money', 'Express rupees and paise in decimal form', 'Easy', '1', 'Theme 7 · ICSE Class 5'],
    ['11', 'Money', 'Addition of Money', 'Add amounts of money', 'Easy', '1', 'Theme 7 · ICSE Class 5'],
    ['11', 'Money', 'Subtraction of Money', 'Subtract amounts of money', 'Easy', '1', 'Theme 7 · ICSE Class 5'],
    ['11', 'Money', 'Multiplication of Money', 'Multiply money by a whole number', 'Medium', '1', 'Theme 7 · ICSE Class 5'],
    ['11', 'Money', 'Division of Money', 'Divide money by a whole number', 'Medium', '1', 'Theme 7 · ICSE Class 5'],
    ['11', 'Money', 'Preparing a Bill', 'Prepare simple bills with multiple items', 'Medium', '2', 'Theme 7 · ICSE Class 5'],

    // Ch 12
    ['12', 'Measurement', 'Units of Measurement', 'Standard units of length, mass and capacity', 'Easy', '1', 'Theme 7 · ICSE Class 5'],
    ['12', 'Measurement', 'Conversion of Units of Measurement', 'Convert between units of length (km, m, cm, mm)', 'Medium', '2', 'Theme 7 · ICSE Class 5'],
    ['12', 'Measurement', 'Conversion of Units — Mass', 'Convert between kg, g, mg', 'Medium', '1', 'Theme 7 · ICSE Class 5'],
    ['12', 'Measurement', 'Conversion of Units — Capacity', 'Convert between kL, L, mL', 'Medium', '1', 'Theme 7 · ICSE Class 5'],
    ['12', 'Measurement', 'Addition and Subtraction of Units of Measurement', 'Add and subtract compound measures of length, mass, capacity', 'Hard', '3', 'Theme 7 · ICSE Class 5'],
    ['12', 'Measurement', 'Multiplication and Division of Units of Measurement', 'Multiply and divide measures by whole numbers', 'Hard', '2', 'Theme 7 · ICSE Class 5'],

    // Ch 13
    ['13', 'Time', 'Converting Bigger Units of Time', 'Convert between hours, minutes, seconds, days, weeks, months, years', 'Medium', '2', 'Theme 7 · ICSE Class 5'],
    ['13', 'Time', 'Operations on Measure of Time', 'Add and subtract measures of time', 'Hard', '3', 'Theme 7 · ICSE Class 5'],
    ['13', 'Time', 'Elapsed Time', 'Find duration between two clock times', 'Medium', '2', 'Theme 7 · ICSE Class 5'],

    // Theme 8: Introduction to Percentage — Ch 14
    ['14', 'Introduction to Percentage', 'Converting a Percent into Fraction or a Decimal', 'Convert % to fraction and decimal', 'Medium', '2', 'Theme 8 · ICSE Class 5'],
    ['14', 'Introduction to Percentage', 'Converting a Fraction and a Decimal into a Percent', 'Convert fraction and decimal to %', 'Medium', '2', 'Theme 8 · ICSE Class 5'],
    ['14', 'Introduction to Percentage', 'Finding Percentage of a Number or Quantity', 'Find x% of a given number or quantity', 'Hard', '2', 'Theme 8 · ICSE Class 5'],

    // Theme 9: Data Handling — Ch 15
    ['15', 'Data Handling', 'Bar Graph', 'Read and draw simple bar graphs', 'Easy', '2', 'Theme 9 · ICSE Class 5'],
    ['15', 'Data Handling', 'Double Bar Graph', 'Read and interpret double bar graphs', 'Medium', '2', 'Theme 9 · ICSE Class 5'],
    ['15', 'Data Handling', 'Line Graph', 'Read and interpret line graphs', 'Medium', '2', 'Theme 9 · ICSE Class 5'],
    ['15', 'Data Handling', 'Pie Chart', 'Read and interpret pie charts', 'Medium', '2', 'Theme 9 · ICSE Class 5'],

    // Theme 10: Patterns — Ch 16
    ['16', 'Patterns', 'Progressive Patterns', 'Identify and continue progressive patterns', 'Easy', '2', 'Theme 10 · ICSE Class 5'],
    ['16', 'Patterns', 'Number Patterns', 'Find rules in number patterns and sequences', 'Medium', '1', 'Theme 10 · ICSE Class 5'],
    ['16', 'Patterns', 'Triangular Numbers', 'Generate and recognise triangular numbers', 'Medium', '1', 'Theme 10 · ICSE Class 5'],
    ['16', 'Patterns', 'Square Numbers', 'Generate and recognise square numbers', 'Medium', '1', 'Theme 10 · ICSE Class 5'],
];

$spreadsheet = new Spreadsheet;
$sheet = $spreadsheet->getActiveSheet();
$sheet->setTitle('Syllabus');

foreach ($headers as $index => $header) {
    $sheet->setCellValue([$index + 1, 1], $header);
}

$rowNumber = 2;
foreach ($rows as $row) {
    foreach ($row as $index => $value) {
        $sheet->setCellValue([$index + 1, $rowNumber], $value);
    }
    $rowNumber++;
}

foreach (range('A', 'G') as $column) {
    $sheet->getColumnDimension($column)->setAutoSize(true);
}

$path = $dir.'/ICSE_Class5_Maths_Syllabus_2026-27.xlsx';
(new Xlsx($spreadsheet))->save($path);

$publicDir = __DIR__.'/../public/samples/syllabus-import';
if (! is_dir($publicDir)) {
    mkdir($publicDir, 0755, true);
}
copy($path, $publicDir.'/ICSE_Class5_Maths_Syllabus_2026-27.xlsx');

fwrite(STDOUT, 'Created '.$path."\n");
fwrite(STDOUT, 'Rows: '.count($rows)." sub-topics across 16 chapters\n");
