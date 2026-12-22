Bundled third-party library: FPDF 1.81 by Olivier Plathey (http://www.fpdf.org/).
The bundled fpdf.php is the copy distributed with Super Orders for Zen Cart
(GPL-2.0), which adds MultiCellHeight() by Loose Chicken Software Development
(credited in the file; Zen Books does not call it), changes two properties
from protected to var, and guards the get_magic_quotes_runtime() call so it
runs on PHP 8. Font definition files are stock FPDF 1.81.
Used by Zen Books to generate check/payroll PDFs. See LICENSE.txt.
Core font definition files are in font/.

Local change (zenX Zen Books): imagedestroy() is only called below PHP 8.5, where it is not deprecated.
