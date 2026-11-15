<?php
/**
 * Traitement de soumission de candidature locative
 * Enregistre la candidature et les documents, puis évalue et définit le statut selon les critères
 */

session_start();
require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/mail-templates.php';

header('Content-Type: application/json');

// Fonction de logging pour debug
function logDebug($message, $data = null) {
    $logMessage = "[CANDIDATURE DEBUG] " . $message;
    if ($data !== null) {
        $logMessage .= " | Data: " . json_encode($data);
    }
    error_log($logMessage);
}

try {
    logDebug("Début du traitement de la candidature");
    
    // Vérifier que la connexion à la base de données est établie
    if (!isset($pdo) || $pdo === null) {
        logDebug("ERREUR CRITIQUE: Connexion à la base de données non établie");
        throw new Exception('Erreur de connexion à la base de données');
    }
    logDebug("Connexion base de données vérifiée");
    
    // Vérification reCAPTCHA (si activé) — lit les paramètres depuis la base de données
    $rcEnabled   = false;
    $rcType      = 'v2';
    $rcSecretKey = '';
    $rcMinScore  = 0.5;
    try {
        $stmtRc = $pdo->prepare("SELECT cle, valeur FROM parametres WHERE groupe = 'recaptcha'");
        $stmtRc->execute();
        foreach ($stmtRc->fetchAll(PDO::FETCH_ASSOC) as $rcRow) {
            switch ($rcRow['cle']) {
                case 'recaptcha_enabled':
                    $rcEnabled = ($rcRow['valeur'] === '1' || $rcRow['valeur'] === 'true');
                    break;
                case 'recaptcha_type':
                    $rcType = $rcRow['valeur'];
                    break;
                case 'recaptcha_secret_key':
                    $rcSecretKey = $rcRow['valeur'];
                    break;
            }
        }
    } catch (Exception $rcEx) {
        // Fallback: use config values if DB is unavailable
        $rcEnabled   = !empty($config['RECAPTCHA_ENABLED']) && $config['RECAPTCHA_ENABLED'];
        $rcSecretKey = $config['RECAPTCHA_SECRET_KEY'] ?? '';
        $rcMinScore  = $config['RECAPTCHA_MIN_SCORE'] ?? 0.5;
        $rcType      = 'v3'; // legacy config was v3
    }

    if ($rcEnabled && $rcSecretKey !== '') {
        // The candidature JS always sends the token as 'recaptcha_response' via AJAX.
        // Also accept 'g-recaptcha-response' as fallback for non-JS V2 native form submits.
        $rcResponse = trim($_POST['recaptcha_response'] ?? '');
        if ($rcResponse === '') {
            $rcResponse = trim($_POST['g-recaptcha-response'] ?? '');
        }

        if (empty($rcResponse)) {
            logDebug("Erreur: Token reCAPTCHA manquant");
            throw new Exception('Vérification reCAPTCHA manquante');
        }
        
        // Vérifier le token reCAPTCHA auprès de Google
        $recaptchaData = [
            'secret'   => $rcSecretKey,
            'response' => $rcResponse,
            'remoteip' => getClientIp(),
        ];
        
        $rcOptions = [
            'http' => [
                'header'  => "Content-type: application/x-www-form-urlencoded\r\n",
                'method'  => 'POST',
                'content' => http_build_query($recaptchaData),
                'timeout' => 5,
            ]
        ];
        
        $rcContext = stream_context_create($rcOptions);
        $rcVerify  = file_get_contents('https://www.google.com/recaptcha/api/siteverify', false, $rcContext);
        if ($rcVerify === false) {
            logDebug("Erreur: API reCAPTCHA injoignable");
            throw new Exception('Service de vérification reCAPTCHA temporairement indisponible. Veuillez réessayer.');
        }
        $rcResult  = json_decode($rcVerify);
        
        if (!$rcResult || !$rcResult->success) {
            logDebug("Erreur: Échec de vérification reCAPTCHA", ['result' => $rcResult]);
            throw new Exception('Échec de la vérification reCAPTCHA');
        }
        
        // V3: check score threshold
        if ($rcType === 'v3' && isset($rcResult->score) && $rcResult->score < $rcMinScore) {
            logDebug("Erreur: Score reCAPTCHA trop bas", ['score' => $rcResult->score]);
            throw new Exception('Vérification de sécurité échouée. Veuillez réessayer.');
        }
        
        logDebug("reCAPTCHA validé", ['type' => $rcType, 'score' => $rcResult->score ?? 'n/a']);
    }
    
    // Vérification du token CSRF
    if (!isset($_POST['csrf_token']) || $_POST['csrf_token'] !== $_SESSION['csrf_token']) {
        logDebug("Erreur: Token CSRF invalide", ['session' => $_SESSION['csrf_token'] ?? 'N/A', 'post' => $_POST['csrf_token'] ?? 'N/A']);
        throw new Exception('Token CSRF invalide');
    }
    
    logDebug("Token CSRF validé");
    
    // Validation des champs obligatoires
    $required_fields = [
        'nom', 'prenom', 'email', 'telephone', 'logement_id',
        'statut_professionnel', 'periode_essai', 'revenus_mensuels', 'type_revenus',
        'situation_logement', 'preavis_donne', 'nb_occupants', 'garantie_visale'
    ];
    
    foreach ($required_fields as $field) {
        if (empty($_POST[$field])) {
            logDebug("Champ manquant: $field");
            throw new Exception("Le champ '$field' est obligatoire");
        }
    }
    
    logDebug("Tous les champs obligatoires sont présents");
    
    // Vérifier les 5 types de documents obligatoires
    $required_doc_types = [
        'piece_identite' => 'Pièce d\'identité ou passeport',
        'bulletins_salaire' => 'Derniers bulletins de salaire',
        'contrat_travail' => 'Contrat de travail',
        'avis_imposition' => 'Dernier avis d\'imposition'
    ];
    
    $missing_docs = [];
    foreach ($required_doc_types as $doc_type => $doc_label) {
        if (empty($_FILES[$doc_type]['name'][0])) {
            $missing_docs[] = $doc_label;
        }
    }
    
    if (!empty($missing_docs)) {
        logDebug("Documents manquants", $missing_docs);
        throw new Exception('Documents manquants : ' . implode(', ', $missing_docs));
    }
    
    logDebug("Tous les documents obligatoires sont présents");
    
    // Vérifier l'acceptation des conditions
    if (!isset($_POST['accepte_conditions'])) {
        logDebug("Conditions non acceptées");
        throw new Exception('Vous devez accepter les conditions de traitement des données');
    }
    
    // Nettoyer et sécuriser les données
    $nom = htmlspecialchars(trim($_POST['nom']), ENT_QUOTES, 'UTF-8');
    $prenom = htmlspecialchars(trim($_POST['prenom']), ENT_QUOTES, 'UTF-8');
    $email = filter_var(trim($_POST['email']), FILTER_VALIDATE_EMAIL);
    $telephone = htmlspecialchars(trim($_POST['telephone']), ENT_QUOTES, 'UTF-8');
    $logement_id = (int)$_POST['logement_id'];
    
    if (!$email) {
        logDebug("Email invalide", ['email' => $_POST['email']]);
        throw new Exception('Email invalide');
    }
    
    logDebug("Données validées", ['nom' => $nom, 'prenom' => $prenom, 'email' => $email, 'logement_id' => $logement_id]);
    
    // Vérifier que le logement existe et est disponible
    $stmt = $pdo->prepare("SELECT * FROM logements WHERE id = ? AND statut = 'disponible'");
    $stmt->execute([$logement_id]);
    $logement = $stmt->fetch(PDO::FETCH_ASSOC);
    
    if (!$logement) {
        logDebug("Logement non disponible", ['logement_id' => $logement_id]);
        throw new Exception('Logement non disponible');
    }
    
    logDebug("Logement trouvé et disponible", ['logement_ref' => $logement['reference']]);
    
    // Début de la transaction
    $pdo->beginTransaction();
    logDebug("Transaction démarrée");
    
    // Générer une référence unique pour la candidature
    $reference_unique = 'CAND-' . date('Ymd') . '-' . strtoupper(bin2hex(random_bytes(4)));
    
    // Générer un token sécurisé pour les réponses par email
    $response_token = bin2hex(random_bytes(32));
    
    // Prepare candidature data for evaluation
    $candidatureData = [
        'statut_professionnel' => $_POST['statut_professionnel'],
        'periode_essai' => $_POST['periode_essai'],
        'revenus_mensuels' => $_POST['revenus_mensuels'],
        'type_revenus' => $_POST['type_revenus'],
        'nb_occupants' => $_POST['nb_occupants'],
        'garantie_visale' => $_POST['garantie_visale']
    ];
    
    // Evaluate candidature immediately to determine initial status
    $evaluation = evaluateCandidature($candidatureData);
    
    // All candidatures are set to 'en_attente' for automatic response processing
    // The cron job will send acceptance or rejection emails after the configured delay
    if (!$evaluation['accepted']) {
        $initialStatut = 'refuse';
        $reponseAutomatique = 'en_attente'; // Changed: schedule rejection email after delay
        $motifRefus = $evaluation['motif'];
    } else {
        $initialStatut = 'en_cours';
        $reponseAutomatique = 'en_attente';
        $motifRefus = null;
    }
    
    logDebug("Candidature evaluated immediately", [
        'accepted' => $evaluation['accepted'],
        'statut' => $initialStatut,
        'reponse_automatique' => $reponseAutomatique,
        'motif' => $evaluation['motif']
    ]);
    
    // Insérer la candidature avec le statut déterminé
    $stmt = $pdo->prepare("
        INSERT INTO candidatures (
            reference_unique, response_token, logement_id, nom, prenom, email, telephone,
            statut_professionnel, periode_essai,
            revenus_mensuels, type_revenus,
            situation_logement, preavis_donne,
            nb_occupants, garantie_visale,
            statut, motif_refus, reponse_automatique, date_soumission
        ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())
    ");
    
    $stmt->execute([
        $reference_unique,
        $response_token,
        $logement_id,
        $nom,
        $prenom,
        $email,
        $telephone,
        $_POST['statut_professionnel'],
        $_POST['periode_essai'],
        $_POST['revenus_mensuels'],
        $_POST['type_revenus'],
        $_POST['situation_logement'],
        $_POST['preavis_donne'],
        $_POST['nb_occupants'],
        $_POST['garantie_visale'],
        $initialStatut,
        $motifRefus, // motif_refus set immediately if candidature is rejected
        $reponseAutomatique
    ]);
    
    $candidature_id = $pdo->lastInsertId();
    logDebug("Candidature insérée", [
        'id' => $candidature_id, 
        'reference' => $reference_unique, 
        'token' => $response_token,
        'statut' => $initialStatut
    ]);
    
    // Créer le dossier uploads pour cette candidature
    $upload_dir = __DIR__ . '/../uploads/candidatures/' . $candidature_id;
    if (!is_dir($upload_dir)) {
        mkdir($upload_dir, 0755, true);
        logDebug("Dossier créé", ['path' => $upload_dir]);
    }
    
    // Traiter les documents uploadés pour chaque type
    $total_uploaded = 0;
    $upload_summary = [];
    $uploaded_files = []; // Conserver les chemins de fichiers pour l'envoi par email
    
    foreach ($required_doc_types as $doc_type => $doc_label) {
        $documents = $_FILES[$doc_type];
        $type_count = 0;
        
        if (!isset($documents['name'])) continue;
        
        for ($i = 0; $i < count($documents['name']); $i++) {
            if ($documents['error'][$i] !== UPLOAD_ERR_OK) {
                logDebug("Erreur upload pour $doc_type", ['error_code' => $documents['error'][$i], 'file' => $documents['name'][$i]]);
                continue;
            }
            
            // Vérifier le type MIME réel
            $finfo = finfo_open(FILEINFO_MIME_TYPE);
            $mime_type = finfo_file($finfo, $documents['tmp_name'][$i]);
            finfo_close($finfo);
            
            $allowed_types = ['application/pdf', 'image/jpeg', 'image/png'];
            if (!in_array($mime_type, $allowed_types)) {
                logDebug("Type MIME non autorisé", ['mime' => $mime_type, 'file' => $documents['name'][$i]]);
                continue;
            }
            
            // Vérifier la taille (max 5 Mo)
            if ($documents['size'][$i] > 5 * 1024 * 1024) {
                logDebug("Fichier trop volumineux", ['size' => $documents['size'][$i], 'file' => $documents['name'][$i]]);
                continue;
            }
            
            // Générer un nom de fichier sécurisé
            $extension = '';
            if ($mime_type === 'application/pdf') {
                $extension = '.pdf';
            } elseif ($mime_type === 'image/jpeg') {
                $extension = '.jpg';
            } elseif ($mime_type === 'image/png') {
                $extension = '.png';
            }
            
            $filename = $doc_type . '_' . $type_count . '_' . bin2hex(random_bytes(8)) . $extension;
            $filepath = $upload_dir . '/' . $filename;
            
            // Déplacer le fichier
            if (move_uploaded_file($documents['tmp_name'][$i], $filepath)) {
                // Enregistrer dans la base de données
                $stmt = $pdo->prepare("
                    INSERT INTO candidature_documents (candidature_id, type_document, nom_fichier, nom_original, chemin_fichier, taille_fichier, mime_type)
                    VALUES (?, ?, ?, ?, ?, ?, ?)
                ");
                $stmt->execute([
                    $candidature_id,
                    $doc_type,
                    $filename,
                    $documents['name'][$i],
                    'candidatures/' . $candidature_id . '/' . $filename,
                    $documents['size'][$i],
                    $mime_type
                ]);
                
                // Ajouter à la liste des fichiers uploadés pour email
                $uploaded_files[] = [
                    'path' => $filepath,
                    'name' => $documents['name'][$i]
                ];
                
                $type_count++;
                $total_uploaded++;
                logDebug("Fichier uploadé", ['type' => $doc_type, 'filename' => $filename, 'original' => $documents['name'][$i]]);
            } else {
                logDebug("Échec du déplacement du fichier", ['from' => $documents['tmp_name'][$i], 'to' => $filepath]);
            }
        }
        
        $upload_summary[$doc_type] = $type_count;
    }
    
    logDebug("Résumé upload", $upload_summary);
    
    if ($total_uploaded === 0) {
        throw new Exception('Aucun document n\'a pu être uploadé');
    }
    
    // Logger l'action
    $logSql = "INSERT INTO logs (candidature_id, action, details, ip_address) VALUES (?, ?, ?, ?)";
    executeQuery($logSql, [$candidature_id, 'Candidature soumise', "Candidature #$candidature_id - $nom $prenom - $total_uploaded documents", getClientIp()]);
    
    // Vérification optionnelle pour diagnostic (peut être désactivée en production pour performance)
    // Utile uniquement si vous rencontrez des problèmes de persistance de données
    if (defined('DEBUG_MODE') && DEBUG_MODE) {
        $stmt = $pdo->prepare("SELECT id, reference_unique, statut FROM candidatures WHERE id = ?");
        $stmt->execute([$candidature_id]);
        $savedCandidature = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$savedCandidature) {
            logDebug("ERREUR CRITIQUE: Candidature non trouvée avant commit", ['candidature_id' => $candidature_id]);
            throw new Exception('Erreur lors de l\'enregistrement de la candidature');
        }
        logDebug("Candidature vérifiée dans la transaction", $savedCandidature);
    }
    
    // Valider la transaction
    $pdo->commit();
    logDebug("Transaction validée et candidature persistée");
    
    // Envoyer un email de confirmation au candidat en utilisant le template de la base de données
    $candidateVariables = [
        'nom' => $nom,
        'prenom' => $prenom,
        'email' => $email,
        'logement' => $logement['reference'],
        'reference' => $reference_unique,
        'date' => date('d/m/Y H:i')
    ];
    
    $emailSent = sendTemplatedEmail('candidature_recue', $email, $candidateVariables);
    
    if (!$emailSent) {
        logDebug("Avertissement: Email de confirmation non envoyé", ['email' => $email]);
    } else {
        logDebug("Email de confirmation envoyé", ['email' => $email]);
    }
    
    // Envoyer une notification aux administrateurs en utilisant le template de la base de données
    $adminVariables = [
        'reference' => $reference_unique,
        'nom' => $nom,
        'prenom' => $prenom,
        'email' => $email,
        'telephone' => $telephone,
        'logement' => $logement['reference'] . ' - ' . $logement['type'],
        'revenus' => formatRevenus($_POST['revenus_mensuels']),
        'statut_pro' => $_POST['statut_professionnel'],
        'date' => date('d/m/Y H:i'),
        'lien_admin' => $config['SITE_URL'] . '/admin-v2/candidature-detail.php?id=' . $candidature_id
    ];
    
    // Envoyer avec les fichiers en pièces jointes
    // Le body est vide car on utilise le template via $adminVariables
    $adminEmailResult = sendEmailToAdmins('Nouvelle candidature reçue - ' . $reference_unique, '', $uploaded_files, true, null, null, $adminVariables);
    if ($adminEmailResult['success']) {
        logDebug("Notification admin envoyée", ['sent_to' => $adminEmailResult['sent_to']]);
        // Log warning if partial success
        if (!empty($adminEmailResult['partial_success'])) {
            logDebug("Attention: Notification partielle", ['errors' => $adminEmailResult['errors']]);
        }
    } else {
        logDebug("Erreur notification admin", ['errors' => $adminEmailResult['errors']]);
    }
    
    // Retourner le succès
    logDebug("Candidature traitée avec succès", ['id' => $candidature_id, 'documents' => $total_uploaded]);
    echo json_encode([
        'success' => true,
        'candidature_id' => $candidature_id,
        'message' => 'Candidature enregistrée avec succès',
        'documents_uploaded' => $total_uploaded
    ]);
    
} catch (Exception $e) {
    // Annuler la transaction en cas d'erreur
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
        logDebug("Transaction annulée");
    }
    
    logDebug("ERREUR", ['message' => $e->getMessage(), 'trace' => $e->getTraceAsString()]);
    
    echo json_encode([
        'success' => false,
        'error' => $e->getMessage(),
        'debug_info' => 'Consultez les logs du serveur pour plus de détails'
    ]);
}
