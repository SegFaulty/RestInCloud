<?php

/**
 * @todo
 * syncfile
 * verify
 *
 * (dump, restore)
 */
class Ric_Server_Cluster_Manager {

	/**
	 * @var Ric_Server_ConfigManager
	 */
	protected $configManager;

	/**
	 * @var Ric_Server_Logger
	 */
	protected $logger = null;

	/**
	 * Ric_Server_Cluster_Manager constructor.
	 * @param Ric_Server_ConfigManager $configManager
	 */
	public function __construct(Ric_Server_ConfigManager $configManager){
		$this->configManager = $configManager;
		$this->logger = new Ric_Server_Logger($configManager, '[CLUSTER]');
	}

	/**
	 * @param string $server
	 * @throws RuntimeException
	 */
	public function addServer($server){
		$response = Ric_Rest_Client::get('http://'.$server.'/', ['info' => 1, 'token' => $this->configManager->getValue('readerToken')]);
		$info = json_decode($response, true);
		if( !H::getIKS($info, 'serverTimestamp') ){
			$this->logger->error(__METHOD__.':'.'server is not responding properly: '.$response);
			throw new RuntimeException('server is not responding properly', 400);
		}
		$remoteServerId = $info['serverId'];
		if( $remoteServerId=='' ){
			$this->logger->error(__METHOD__.':'.'server ('.$server.')has no serverId');
			throw new RuntimeException('server ('.$server.')has no serverId', 400);
		}
		$myServerId = $this->configManager->getValue('serverId');
		if( $remoteServerId==$myServerId ){
			$msg = 'whoaa, the server you want to add ('.$server.') is the same as me('.$this->getOwnHostPort().') because we both have the same serverId ('.$myServerId.')';
			$this->logger->error(__METHOD__.':'.$msg);
			throw new RuntimeException($msg, 400);
		}
		$servers = $this->configManager->getValue('servers');
		if( !in_array($server, $servers) ){
			$servers[] = $server;
			$this->configManager->setRuntimeValue('servers', $servers);
		}else{
			// seerver is already added, ignore silently
		}
	}

	/**
	 * join a existing cluster
	 * get all servers of the given clusterMember an send an addServer to all
	 * if it fails, the cluster is in inconsistent state, send leaveCluster command
	 * @param string $server
	 * @throws RuntimeException
	 */
	public function joinCluster($server){
		$ownServer = $this->getOwnHostPort();
		$response = Ric_Rest_Client::get('http://'.$server.'/', ['info' => 1, 'token' => $this->configManager->getValue('adminToken')]);
		$info = json_decode($response, true);
		if( isset($info['config']['servers']) ){
			$serversToJoin = $info['config']['servers'];                    // get servers from cluster server
			$serversToJoin[] = $server;                                     // add cluster server
			$serversToJoin = array_diff($serversToJoin, [$ownServer]);      // remove me in case of an double joinCluster glitch
			$serversToJoin = array_unique($serversToJoin);                  // make it unique
			$joinedServers = [];
			foreach( $serversToJoin as $clusterServer ){
				$response = Ric_Rest_Client::post('http://'.$clusterServer.'/', ['action' => 'addServer', 'addServer' => $ownServer, 'token' => $this->configManager->getValue('adminToken')]);
				if( !$this->isResponseStatusOk($response) ){
					$msg = 'join cluster failed! addServer to '.$clusterServer.' failed! ['.$response.'] Inconsitent cluster state! I\'m added to this servers (please remove me): '.join('; ', $joinedServers);
					$this->logger->error(__METHOD__.':'.$msg);
					throw new RuntimeException($msg, 400);
				}
				$joinedServers[] = $clusterServer;
			}
			$this->configManager->setRuntimeValue('servers', $serversToJoin);
		}else{
			$this->logger->error(__METHOD__.':'.'cluster node is not responding properly: '.$response);
			throw new RuntimeException('cluster node is not responding properly', 400);
		}
	}

	/**
	 * remove selected or "all" servers
	 * @param $server
	 */
	public function removeServer($server){
		$this->removeServerFromConfig($server);
	}

	/**
	 * leaving a cluster
	 * send removeServer to all servers
	 * if it fails, the cluster is in inconsistent state, send leaveCluster command
	 * @throws RuntimeException
	 */
	public function leaveCluster(){
		$ownServer = $this->getOwnHostPort();
		list($leavedServers, $errorMsg) = $this->removeServerFromCluster($ownServer);
		$this->configManager->setRuntimeValue('servers', []);

		if( $errorMsg!='' ){
			$this->logger->error(__METHOD__.':'.'leaveCluster failed! '.$errorMsg.' Inconsitent cluster state! (please remove me manually) succesfully removed from: '.join('; ', $leavedServers));
			throw new RuntimeException('leaveCluster failed! '.$errorMsg.' Inconsitent cluster state! (please remove me manually) succesfully removed from: '.join('; ', $leavedServers), 400);
		}
	}

	/**
	 * remove a server from the cluster
	 * send removeServer to all servers
	 * @param string $server
	 * @throws RuntimeException
	 */
	public function removeFromCluster($server){
		list($leavedServers, $errorMsg) = $this->removeServerFromCluster($server);
		if( $errorMsg!='' ){
			$msg = 'removeFromCluster failed! '.$errorMsg.' Inconsitent cluster state! (please remove me manually) succesfully removed from: '.join('; ', $leavedServers);
			$this->logger->error(__METHOD__.':'.$msg);
			throw new RuntimeException($msg, 400);
		}
	}

	/**
	 * leaving a cluster
	 * send removeServer to all servers
	 * if it fails, the cluster is in inconsistent state, send leaveCluster command
	 * @param $server
	 * @return array
	 */
	protected function removeServerFromCluster($server){
		$leftServers = [];
		$errorMsg = '';
		foreach( $this->configManager->getValue('servers') as $clusterServer ){
			$response = Ric_Rest_Client::post('http://'.$clusterServer.'/', ['action' => 'removeServer', 'removeServer' => $server, 'token' => $this->configManager->getValue('adminToken')]);
			if( !$this->isResponseStatusOk($response) ){
				$errorMsg .= 'removeServer failed from '.$clusterServer.' failed! ['.$response.']';
				$this->logger->error(__METHOD__.':'.$errorMsg);
			}else{
				$leftServers[] = $clusterServer;
			}
		}
		$this->removeServerFromConfig($server);
		return [$leftServers, $errorMsg];
	}

	/**
	 * todo check if parameter value all is wanted
	 * @param $server
	 */
	protected function removeServerFromConfig($server){
		if( $server=='all' ){
			$servers = [];
		}else{
			$servers = array_diff($this->configManager->getValue('servers'), [$server]);
		}
		$this->configManager->setRuntimeValue('servers', $servers);
	}

	/**
	 * count the servers that hold a valid copy of the file
	 * every server computes the sha1 of the whole file for the check
	 * a cold file of 12 GB took 115 s, so the request timeout scales with the file size
	 * @param string $fileName
	 * @param string $version
	 * @param string $sha1
	 * @param int $fileSize file size in bytes, 0 keeps the minimum timeout of 60 s
	 * @return int
	 */
	public function getReplicaCount($fileName, $version, $sha1, $fileSize = 0){
		$replicas = 0;
		$curlOptions = [];
		$curlOptions[CURLOPT_TIMEOUT] = max(60, intval($fileSize / 1024 / 1024 / 20)); // speed: 20 MB per second for reading and hashing the file
		foreach( $this->configManager->getValue('servers') as $server ){
			try{
				$serverUrl = 'http://'.$server.'/';
				// check file
				$url = $serverUrl.$fileName.'?check&version='.$version.'&sha1='.$sha1.'&minReplicas=0&token='.$this->configManager->getValue('readerToken'); // &minReplicas=0  otherwise loopOfDeath
				$headers = [];
				$response = Ric_Rest_Client::get($url, [], $headers, null, $curlOptions);
				if( $this->isResponseStatusOk($response) ){
					$replicas++;
				}else{
					$this->logger->warn(__METHOD__.':'.'replica check not ok, server: '.$server.' file: '.$fileName.' response: '.substr($response, 0, 300));
				}
			}catch(Exception $e){
				// the exception message contains the url with the token, so log the class and the code only (curl code 28 is a timeout)
				$this->logger->warn(__METHOD__.':'.'replica check failed, server: '.$server.' file: '.$fileName.' timeout: '.$curlOptions[CURLOPT_TIMEOUT].'s exception: '.get_class($e).' code: '.$e->getCode());
			}
		}
		return $replicas;
	}
	
	/**
	 * sync file to other servers
	 * upload (put) if necessary
	 * returns empty string if all is fine
	 * @param $fileName
	 * @param string $filePath
	 * @param string $retention
	 * @return array|string
	 */
	public function syncFile($fileName, $filePath, $retention){
		$result = '';
		$sha1 = sha1_file($filePath);
		$this->logger->debug(__METHOD__.':'.'file: '.$fileName.' retention: '.$retention.' sha1: '.$sha1);
		foreach( $this->configManager->getValue('servers') as $server ){
			try{
				$this->logger->debug(__METHOD__.':'.'pushFileToServer: '.$server.' '.$fileName.' '.$retention.' '.$sha1);
				$result .= $this->pushFileToServer($server, $fileName, $filePath, $retention, $sha1);
			}catch(Exception $e){
				$this->logger->error(__METHOD__.':'.'failed pushFileToServer: '.$server.' '.$fileName.' '.$retention.' '.$sha1.' Error:'.$e->getMessage());
				$result .= 'failed to upload to '.$server.PHP_EOL;
			}
		}
		return trim($result);
	}

	/**
	 * returns empty string on success
	 * @param string $server
	 * @param $fileName
	 * @param $filePath
	 * @param $retention
	 * @param $sha1
	 * @return string
	 */
	public function pushFileToServer($server, $fileName, $filePath, $retention, $sha1 = ''){
		$result = '';
		if( $sha1=='' ){
			$sha1 = sha1_file($filePath);
		}
		$timestamp = filemtime($filePath);
		$serverUrl = 'http://'.$server.'/';
		// try to refresh file, no retention allowed
		$url = $serverUrl.$fileName.'?sha1='.$sha1.'&timestamp='.$timestamp.'&noSync=1&token='.$this->configManager->getValue('writerToken');
		$response = Ric_Rest_Client::post($url);
		if( !$this->isResponseStatusOk($response) ){
			// refresh failed, upload
			$this->logger->debug(__METHOD__.':'.'refreshFile not ok, push file to server: '.$server.' file: '.$fileName.' retention:'.$retention.' sha1:'.$sha1);
			$url = $serverUrl.$fileName.'?sha1='.$sha1.'&timestamp='.$timestamp.'&retention='.$retention.'&noSync=1&token='.$this->configManager->getValue('writerToken');
			$curlOptions = [];
			$curlOptions[CURLOPT_TIMEOUT] = max(180, intval(filesize($filePath) / 1024 / 1024)); // speed: 1 MB pro sekunde
			$response = Ric_Rest_Client::putFile($url, $filePath, $headers, null, $curlOptions);
			if( !$this->isResponseStatusOk($response) ){
				$result = 'failed to upload '.basename($filePath).' to '.$server.' :'.$response.PHP_EOL;
				$this->logger->error(__METHOD__.':'.'failed to push file '.$server.' file: '.$fileName.' retention:'.$retention.' sha1:'.$sha1.' response: '.$response);
			}else{
				$this->logger->info(__METHOD__.':'.'file successfully pushed server: '.$server.' file: '.$fileName.' retention:'.$retention.' sha1:'.$sha1);
			}
		}else{
			$this->logger->debug(__METHOD__.':'.'refreshFile was ok, no upload: server: '.$server.' file: '.$fileName.' retention:'.$retention.' sha1:'.$sha1);
		}
		return $result;
	}

	/**
	 * delete file from other servers
	 * returns deleted files count
	 * @param $fileName
	 * @param $version
	 * @param string $error
	 * @return int
	 */
	public function deleteFile($fileName, $version, &$error = ''){
		$deletedCount = 0;
		foreach( $this->configManager->getValue('servers') as $server ){
			try{
				$serverUrl = 'http://'.$server.'/';
				$url = $serverUrl.$fileName.'?version='.$version.'&noSync=1&token='.$this->configManager->getValue('writerToken');
				$serverResponse = Ric_Rest_Client::delete($url);
				$serverResult = json_decode($serverResponse, true);
				if( isset($serverResult['filesDeleted']) ){
					$deletedCount += $serverResult['filesDeleted'];
				}else{
					$error = trim($error."\n".'failed at delete from '.$server.' :'.$serverResponse);
					$this->logger->error(__METHOD__.':'.$error);
				}
			}catch(Exception $e){
				$error = trim($error."\n".'failed to delete from '.$server.'!');
				$this->logger->error(__METHOD__.':'.$error.' msg: '.$e->getMessage());
			}
		}
		return $deletedCount;
	}

	/**
	 * get the own address
	 * @throws RuntimeException
	 */
	public function getOwnHostPort(){
		static $hostName = '';
		if( empty($hostName) ){
			$hostName = $this->configManager->getValue('hostPort');
			if( empty($hostName) AND strstr(gethostname(), '.')!==false ){
				$hostName = gethostname();
			}
			if( empty($hostName) ){
				// autodetect host port
				$hostName = $_SERVER['HTTP_HOST'];
				if( $_SERVER['SERVER_PORT']!=80 ){
					$hostName .= ':'.$_SERVER['SERVER_PORT'];
				}
				$this->configManager->setRuntimeValue('hostPort', $hostName);
			}
			if( empty($hostName) ){
				$msg = 'wrong hostname: ['.$hostName.'] - hostPort in config is missing and "hostname"-command returns not an host name with ".", and autodetection faileds $_SERVER[HTTP_HOST], so can not perform remote operation, please set "hostPort" in config or hostname on host to a reachable value (FQH: ric.example.com:3333)';
				$this->logger->error(__METHOD__.':'.$msg);
				throw new RuntimeException($msg);
			}
		}
		return $hostName;
	}

	/**
	 * check result (array) or response (json) for 'status'=>'OK'
	 *
	 * @param $responseOrResult
	 * @return bool
	 */
	protected function isResponseStatusOk($responseOrResult){
		if( !is_array($responseOrResult) ){
			$responseOrResult = json_decode($responseOrResult, true);
		}
		return H::getIKS($responseOrResult, 'status')==='OK';
	}

}
