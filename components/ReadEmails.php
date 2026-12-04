<?php

namespace d3yii2\d3pop3\components;

use d3system\helpers\D3FileHelper;
use d3yii2\d3pop3\models\D3pop3ConnectingSettings;
use DateTime;
use Throwable;
use Yii;
use d3yii2\d3pop3\models\D3pop3Email;
use d3yii2\d3imap\Mailbox;
use d3yii2\d3imap\ImapConnection;
use yii\helpers\FileHelper;
use yii\helpers\VarDumper;

class ReadEmails
{

    /**
     * @param EmailContainerInerface $cc
     * @param string $containerClass
     * @param bool $debug
     * @return bool false, if some mailbox could not be read
     * @throws \yii\base\Exception
     */
    public static function readImap(EmailContainerInerface $cc, string $containerClass, bool $debug = true)
    {

        $error = false;

        $tempDirectory = D3FileHelper::getRuntimeDirectoryPath('imaptemp');

        while ($cc->featchData()) {
            self::ensureDbConnection();
            if (Yii::$app->has('SysCmp') && $sysCompanyId = $cc->getSysCompanyId()) {
                Yii::$app->SysCmp->setActiveId($sysCompanyId);
            }
            try {
                $imapConnection = new ImapConnection();
                $imapConnection->imapPath = $cc->getImapPath();
                $imapConnection->imapLogin = $cc->getUserName();
                $imapConnection->imapPassword = $cc->getPassword();
                $imapConnection->serverEncoding = 'utf-8'; // utf-8 default.
                $imapConnection->attachmentsDir = $tempDirectory;
                $imapConnection->activeFolder = $cc->getActiveFolder();
            } catch (Throwable $e) {
                $message = 'Container class: ' . $containerClass . PHP_EOL .
                    'connectionDetails: ' . VarDumper::dumpAsString(self::hidePassword($cc->dumConnectionData())) . PHP_EOL .
                    'Error: ' . $e->getMessage() . PHP_EOL .
                     $e->getTraceAsString()
                ;
                self::error($cc, $message, $debug);
                $error = true;
                continue;
            }

            $connectionMessage = 'Connect to ' . $cc->getImapPath() . ' folder: ' . $cc->getActiveFolder()
                . ' userName: ' . $cc->getUserName() . ' (id=' . $cc->getId() . ')';
            if ($debug) {
                echo $connectionMessage . PHP_EOL;
            }

            /**
             * connect to IMAP
             */
            $mailbox = null;
            try {

                Action::read($cc->getId());

                $mailbox = new Mailbox($imapConnection);
                $mailbox->readMailParts = false;

                if($cc->getMarkAsRead()){
                    $mailsIds = $mailbox->searchMailboxUnseen();
                }else {
                    $mailsIds = $mailbox->searchMailbox();
                }
                if (!$mailsIds) {
                    if ($debug) {
                        echo 'Mailbox is empty' . PHP_EOL;
                    }
                    $mailbox->disconnect();
                    continue;
                }
                if ($debug) {
                    echo 'Messages count:' . count($mailsIds) . PHP_EOL;
                }
            } catch (Throwable $e) {
                $message = 'Container class: ' . $containerClass . PHP_EOL .
                    'connectionMessage: ' . $connectionMessage . PHP_EOL .
                    'Details: ' . print_r(self::hidePassword($cc->dumConnectionData()), true) . PHP_EOL .
                    'Error: ' . $e->getMessage();
                self::error($cc, $message, $debug);
                $error = true;
                if ($mailbox) {
                    $mailbox->disconnect();
                }
                continue;
            }
            $expungeMails = false;
            foreach ($mailsIds as $i => $mailId) {

                try {
                    $msg = $mailbox->getMail($mailId, false);
                } catch (Throwable $e) {
                    $message = 'Container class: ' . $containerClass . PHP_EOL .
                        'connectionDetails: ' . $connectionMessage . PHP_EOL .
                        'Can not read mail UID ' . $mailId . ': ' . $e->getMessage();
                    self::error($cc, $message, $debug, $e);
                    continue;
                }
                if ($debug) {
                    echo $i . ' Subject:' . $msg->subject . PHP_EOL;
                    echo $i . ' Date:' . $msg->date . PHP_EOL;
                    echo $i . ' MessageId:' . $msg->messageId . PHP_EOL;
                }

                self::ensureDbConnection();
                if (D3pop3Email::findOne(['email_id' => $msg->messageId])) {
                    if ($debug) {
                        echo $i . ' Message already loaded' . PHP_EOL;
                    }
                    $nowDate = new DateTime();
                    $msgDate = new DateTime($msg->date);
                    if($nowDate->diff($msgDate)->format('%a') > $cc->getDeleteAfterDays()){
                        if ($debug) {
                            echo $i . ' Delete message (expire days = ' . $cc->getDeleteAfterDays() . ') ' . PHP_EOL;
                        }
                        try {
                            $mailbox->deleteMail($mailId);
                            $expungeMails = true;
                        } catch (Throwable $e) {
                            $message = 'Container class: ' . $containerClass . PHP_EOL .
                                'connectionDetails: ' . $connectionMessage . PHP_EOL .
                                'Can not delete mail UID ' . $mailId . ': ' . $e->getMessage();
                            self::error($cc, $message, $debug, $e);
                        }
                    }
                    continue;
                }

                $transaction = Yii::$app->db->beginTransaction();
                try {
                    /**
                     * load attachments and bodies
                     */
                    $msg = $mailbox->getMailParts($msg);

                    $d3mail = new D3Mail();
                    $d3mail->setEmailId($msg->messageId)
                        ->setSubject($msg->subject)
                        ->setEmailDatetime($msg->date)
                        ->setBodyPlain($msg->textPlain)
                        ->setBodyHtml($msg->textHtml)
                        ->setFromName($msg->fromName)
                        ->setFromEmail($msg->fromAddress)
                        ->setEmailContainerClass($containerClass)
                        ->setEmailContainerId($cc->getId())
                        ->setEmailId($msg->messageId);

                    if (($containerClass === SettingEmailContainer::class) && $setting = D3pop3ConnectingSettings::find()
                            ->andWhere([
                                'id' => $cc->getId(),
                                'deleted' => 0
                            ])
                            ->one()) {
                            $d3mail->addSendReceiveToInCompany($setting->sys_company_id);
                        }

                    foreach ($msg->to as $toEmail => $toName) {
                        $d3mail->addAddressTo($toEmail, $toName);
                    }

                    foreach ($msg->cc as $ccEmail => $ccName) {
                        $d3mail->addAddressTo($ccEmail, $ccName);
                    }

                    foreach ($msg->replyTo as $rtEmail => $rtName) {
                        $d3mail->addAddressTo($rtEmail, $rtName);
                    }

                    foreach ($msg->getAttachments() as $t) {
                        if ($debug) {
                            echo $i . ' A:' . $t->name . PHP_EOL;
                        }
                        $d3mail->addAttachment($t->name, $t->filePath);
                    }
                    $d3mail->save();
                    if($cc->getMarkAsRead()) {
                        $mailbox->markMailAsRead($mailId);
                        $expungeMails = true;
                    }

                    $transaction->commit();

                    if ($debug) {
                        echo PHP_EOL;
                    }
                } catch (Throwable $e) {
                    $transaction->rollBack();
                    $message = 'Container class: ' . $containerClass . PHP_EOL .
                        'connectionDetails: ' . $connectionMessage . PHP_EOL .
                        'Error: ' . $e->getMessage()
                    ;
                    self::error($cc, $message, $debug, $e);
                    continue;
                }
            }

            if($expungeMails){
                try {
                    $mailbox->expungeDeletedMails();
                } catch (Throwable $e) {
                    $message = 'Container class: ' . $containerClass . PHP_EOL .
                        'connectionDetails: ' . $connectionMessage . PHP_EOL .
                        'Expunge error: ' . $e->getMessage();
                    self::error($cc, $message, $debug, $e);
                }
            }
            $mailbox->disconnect();
        }

        /**
         * remove all attachment files
         */
        $files = FileHelper::findFiles($tempDirectory);
        foreach ($files as $f) {
            unlink($f);
        }
        return !$error;
    }

    /**
     * Reading a mailbox can take longer than the MySQL wait_timeout, and the server
     * closes the idle connection ("2006 MySQL server has gone away").
     * Reconnect before the next database work. Never inside an open transaction.
     */
    private static function ensureDbConnection(): void
    {
        $db = Yii::$app->db;
        if (!$db->getIsActive() || $db->getTransaction() !== null) {
            return;
        }
        try {
            $db->createCommand('SELECT 1')->queryScalar();
        } catch (Throwable $e) {
            // PDO may raise a PHP warning first, which Yii turns into ErrorException
            Yii::warning('DB connection lost, reconnecting: ' . $e->getMessage());
            $db->close();
            $db->open();
        }
    }

    private static function error(EmailContainerInerface $cc, string $message, bool $debug, ?Throwable $e = null): void
    {
        if ($debug) {
            echo $message . PHP_EOL;
        }
        Yii::error($message . ($e ? PHP_EOL . $e->getTraceAsString() : ''));
        Action::error($cc->getId(), $message);
    }

    private static function hidePassword(array $connectionData): array
    {
        if (isset($connectionData['password'])) {
            $connectionData['password'] = '***';
        }
        return $connectionData;
    }

}
