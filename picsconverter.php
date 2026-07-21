<?PHP
	// директория в которой ищет файлы. Считается от директории в которой этот файл.
	// Если работу надо провести в директории, где находится данный скрипт, тогда вместо www2 пишем пустую строку.
	define("INNER_DIR", 'www/wp-content/uploads/2025'); 
	
	
	//*****************************************************************************************************************
	define("INNER_DIR_SLASHES", '/'.rtrim(str_replace('\\', '/', INNER_DIR), '/') . '/');
	define('ROOT', rtrim(str_replace('\\', '/', dirname(__FILE__).INNER_DIR_SLASHES), '/') . '/');
	define("BACKUP_DIR", 'backups-site');

	$deny_dirs = array(
		BACKUP_DIR,
	);

	$deny_exts = array(

	);

	// разрешенные расширения
	// Если сюда добавить расширение файла, то массив запрещенных работать не будет
	// Если этот массив не пустой, тогда то, что в нем - разрешено, остальное - запрещено
	// Удобно, чтобы забирать определенные файлы по типу, например - все php или все jpg
	$allowed_exts = [
		//'avif',
		
		'jpg',
		'jpeg',
		'png', 
		'JPG',
		'JPEG',
		'PNG'
		
	];

	$cfg = [
		'show_packed_files' => false,
		'show_deny_files' => false,
		'show_deny_dirs' => false,
		'show_packed_dirs' => false,
	];

	function human_size($bytes){
		$bytes = floatval($bytes);

		$arBytes = array(
			0 => array(
				"UNIT" => "Tb",
				"VALUE" => pow(1024, 4)
			),
			1 => array(
				"UNIT" => "Gb",
				"VALUE" => pow(1024, 3)
			),
			2 => array(
				"UNIT" => "Mb",
				"VALUE" => pow(1024, 2)
			),
			3 => array(
				"UNIT" => "Kb",
				"VALUE" => 1024
			),
			4 => array(
				"UNIT" => "bytes",
				"VALUE" => 1
			),
		);

		$result = '';
		foreach($arBytes as $arItem)
		{
			if($bytes >= $arItem["VALUE"])
			{
				$result = $bytes / $arItem["VALUE"];
				$result = str_replace(".", "," , strval(round($result, 2)))." ".$arItem["UNIT"];
				break;
			}
		}
		return $result;
	}

	$files_dir = rtrim(ROOT, '/');
	
	$counter = [
		'deny_dirs' => 0,
		'packed_dirs' => 0,

		'deny_files' => 0,
		'packed_files' => 0,
		'packed_files_size' => 0
	];

	$dirs = [
		'deny_dirs' => [],
		'packed_dirs' => []
	];

	$files = [
		'deny_files' => [],
		'packed_files' => []
	];


	function execWithTimeout(string $cmd, int $timeout_sec): array
	{
		// File descriptors passed to the process.
		$descriptors = [
			['pipe', 'r'],  // stdin
			['pipe', 'w'],  // stdout
			['pipe', 'w'],  // stderr
		];
	 
		$startTime = microtime(true);
	 
		// Start the process.
		$process = proc_open($cmd, $descriptors, $pipes);
	 
		if (!is_resource($process)) {
			throw new Exception('Could not execute process');
		}
	 
		// Set the pipes to non-blocking
		foreach ($pipes as $pipe) {
			stream_set_blocking($pipe, false);
		}
	 
		// Turn the timeout into milliseconds.
		$timeoutMillis = $timeout_sec * 1000;
	 
		// Output buffer.
		$buffer = '';
	 
		do {
			// collect stdout and stderr both, but you can do it separately if you want
			$buffer .= stream_get_contents($pipes[1]).stream_get_contents($pipes[2]);
	 
			//sleep for some time (1ms) and verify the time limit and the process status
			usleep(1000);
	 
			$status = proc_get_status($process);
			$exitCode = $status['exitcode']; // exitcode = -1 when still running
		} while (!exceededTimeout($startTime, $timeoutMillis) && $status['running']);
	 
		// read the remaining data from pipes
		$buffer .= stream_get_contents($pipes[1]).stream_get_contents($pipes[2]);
	 
		// Close all streams
		foreach ($pipes as $pipe) {
			fclose($pipe);
		}
	 
		// Close the process
		proc_close($process);
	 
		// Return array for test purposes. You can handle exit code right here and throw exception if exitcode !=0
		return [$exitCode, $buffer];
	}
	 
	function exceededTimeout(float $startTime, int $timeoutMillis): bool
	{
		$exceededTimeLimit = $startTime * 1000 + $timeoutMillis < microtime(true) * 1000;
	 
		if ($exceededTimeLimit) {
			throw new Exception(sprintf(
				'The process exceeded the timeout of %d seconds.',
				$timeoutMillis / 1000,
			));
		}
	 
		return false;
	}


	function dir_run($path) {
		global $counter;
		global $deny_dirs;
		global $deny_exts;
		global $dirs;
		global $files;

		$path = rtrim($path, '/');
		$dir = opendir($path);
		if (!$dir) {
			return 0;
		}

		$i = 1;
		while (false !== ($file = readdir($dir))) {
			if ($file == '.' || $file == '..') {
				continue;
			} 
			
			if (is_dir($path . DIRECTORY_SEPARATOR . $file)) {
				if (in_array($file, $deny_dirs)){
					$counter['deny_dirs']++;
					$dirs['deny_dirs'][] = $path . DIRECTORY_SEPARATOR . $file;
					continue;
				}
				$counter['packed_dirs']++;
				$dirs['packed_dirs'][] = $file;
				dir_run($path . DIRECTORY_SEPARATOR . $file);
			} else {
				if (in_array(pathinfo($file, PATHINFO_EXTENSION), $deny_exts)){
					$counter['deny_files']++;
					$files['deny_files'][] = $file;
					continue;
				}
				$counter['packed_files']++;
				$counter['packed_files_size'] += filesize($path . DIRECTORY_SEPARATOR . $file);
				$files['packed_files'][] = $path . DIRECTORY_SEPARATOR .$file;
			}
		} // while

		closedir($dir);
	}


	function dir_run_allowed($path) {
		global $counter;
		global $deny_dirs;
		global $deny_exts;
		global $dirs;
		global $files;
		global $allowed_exts;

		$path = rtrim($path, '/');
		$dir = opendir($path);
		if (!$dir) {
			return 0;
		}

		$i = 1;
		while (false !== ($file = readdir($dir))) {
			if ($file == '.' || $file == '..') {
				continue;
			} 
			
			if (is_dir($path . DIRECTORY_SEPARATOR . $file)) {
				if (in_array($file, $deny_dirs)){
					$counter['deny_dirs']++;
					$dirs['deny_dirs'][] = $path . DIRECTORY_SEPARATOR . $file;
					continue;
				}
				$counter['packed_dirs']++;
				$dirs['packed_dirs'][] = $file;
				dir_run_allowed($path . DIRECTORY_SEPARATOR . $file);
			} else {
				if (in_array(pathinfo($file, PATHINFO_EXTENSION), $allowed_exts)){
					$counter['packed_files']++;
					$counter['packed_files_size'] += filesize($path . DIRECTORY_SEPARATOR . $file);
					$files['packed_files'][] = $path . DIRECTORY_SEPARATOR .$file;
				}
			}
		} // while

		closedir($dir);
	}


	// *****************************************************************************************************************************
	// Далее механизм сбора статистики

	if (count($allowed_exts) > 0){
		dir_run_allowed($files_dir);
	} else {
		dir_run($files_dir);
	}


	echo 'Path is '.$files_dir.PHP_EOL;
	
	echo 'Found '.$counter['packed_files'].' files, size is '.human_size($counter['packed_files_size']).' '.PHP_EOL;
	echo 'Statictics: deny_dirs: '.$counter['deny_dirs'].', packed_dirs: '.$counter['packed_dirs'].', deny_files: '.$counter['deny_files'].PHP_EOL;

	if ($cfg['show_deny_dirs'] && count($dirs['deny_dirs']) > 0){
		echo 'Deny_dirs list: ('.count($dirs['deny_dirs']).')'.PHP_EOL;
		$i = 1;
		foreach($dirs['deny_dirs'] as $deny_dir){
			echo "\t".$i++.' -> ' . "\033[33m". $deny_dir . "\033[0m" . PHP_EOL;		
			if ($i >= 50) break;
		}
		echo PHP_EOL;
	}

	if ($cfg['show_packed_dirs'] && count($dirs['packed_dirs']) > 0){
		echo 'Packed_dirs list: ('.count($dirs['packed_dirs']).')'.PHP_EOL;
		$i = 1;
		foreach($dirs['packed_dirs'] as $packed_dir){
			echo "\t".$i++.' -> ' . "\033[32m". $packed_dir . "\033[0m" . PHP_EOL;		
			if ($i >= 50) break;
		}
		echo PHP_EOL;
	}

	if ($cfg['show_deny_files'] && count($files['deny_files']) > 0){
		echo 'Deny_files list: ('.count($files['deny_files']).')'.PHP_EOL;
		$i = 1;
		foreach($files['deny_files'] as $deny_file){
			echo "\t".$i++.' -> ' . "\033[36m". $deny_file . "\033[0m" . PHP_EOL;		
			if ($i >= 50) break;
		}
		echo PHP_EOL;
	}

	if ($cfg['show_packed_files'] && count($files['packed_files']) > 0){
		echo 'Packed_files list: ('.count($files['packed_files']).')'.PHP_EOL;
		$i = 1;
		foreach($files['packed_files'] as $packed_file){
			echo "\t".$i++.' -> ' . "\033[91m". $packed_file . "\033[0m" . PHP_EOL;		
			if ($i >= 100) break;
		}
		echo PHP_EOL;
	}

	//**********************************************************************************************************************************
	// Convert to webp and avif

	echo 'Converting... wait...'.PHP_EOL;
	
	$count = 0;
	foreach($files['packed_files'] as $picture_file){
		if (!file_exists($picture_file . '.avif')){
			execWithTimeout('avifenc --min 30 --max 45 --speed 3 --jobs 4 --yuv 420 -d 8 --codec aom "'.$picture_file.'" "'.$picture_file.'.avif"', 300);
		}
//		if (!file_exists($picture_file . '.webp')){
//			execWithTimeout('cwebp -quiet -q 90 "'.$picture_file.'" -o "'.$picture_file.'.webp"', 10);
//		}

		//unlink($picture_file);
		$count++;
		if (($count % 10) == 0) echo "*";
		if (($count % 100) == 0) echo "\rОбработано ".$count." файлов из ".count($files['packed_files'])."                     ";
	}
	
	echo ' - ok'.PHP_EOL;