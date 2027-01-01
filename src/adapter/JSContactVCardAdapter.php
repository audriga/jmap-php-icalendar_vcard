<?php

namespace OpenXPort\Adapter;

use OpenXPort\Jmap\JSContact\ContactCard;
use OpenXPort\Jmap\JSContact\Name;
use OpenXPort\Jmap\JSContact\NameComponent;
use OpenXPort\Jmap\JSContact\Nickname;
use OpenXPort\Jmap\JSContact\Organization;
use OpenXPort\Jmap\JSContact\OrgUnit;
use OpenXPort\Jmap\JSContact\Title;
use OpenXPort\Jmap\JSContact\Note;
use OpenXPort\Jmap\JSContact\EmailAddress;
use OpenXPort\Jmap\JSContact\Phone;
use OpenXPort\Jmap\JSContact\OnlineService;
use OpenXPort\Jmap\JSContact\Address;
use OpenXPort\Jmap\JSContact\AddressComponent;
use OpenXPort\Jmap\JSContact\Anniversary;
use OpenXPort\Jmap\JSContact\Relation;
use OpenXPort\Jmap\JSContact\LanguagePref;
use OpenXPort\Jmap\JSContact\PersonalInformation;
use OpenXPort\Jmap\JSContact\SpeakToAs;
use OpenXPort\Jmap\JSContact\Pronouns;
use OpenXPort\Jmap\JSContact\Directory;
use OpenXPort\Jmap\JSContact\Link;
use OpenXPort\Jmap\JSContact\Media;
use OpenXPort\Jmap\JSContact\SchedulingAddress;
use OpenXPort\Jmap\JSContact\CryptoKey;
use OpenXPort\Jmap\JSContact\Calendar;
use OpenXPort\Jmap\JSContact\Author;
use OpenXPort\Util\AdapterUtil;
use OpenXPort\Util\JSContactVCardAdapterUtil as Util;
use OpenXPort\Util\Logger;
use Sabre\VObject;
use Sabre\VObject\Property;
use Sabre\VObject\ParseException;

/**
 * Generic adapter to convert between vCard <-> JSContact.
 * Strictly follows the "JSContact: Converting from and to vCard" spec (RFC 9555)
 */
class JSContactVCardAdapter extends AbstractAdapter
{
    protected $logger;

    /** @var VObject\Component\VCard */
    protected $vCard;

    /** @var string */
    protected $rawVCard;

    protected $vCardChildren = [];

    /**
     * @var array<string, X> OXP-specific properties not present in vCard or JSContact:
     *  * addressBookId
     *  * vCardProps
     *      https://www.ietf.org/archive/id/draft-ietf-calext-jscontact-vCard-06.html#name-property-vCardprops
     *  * vCardParams array<PropertyName, array<ObjectId, array<Property, Value>>>
     *      https://www.ietf.org/archive/id/draft-ietf-calext-jscontact-vCard-06.html#name-property-vCardparams
     */
    protected $oxpProperties = [];

    /**
     * Base (non-"X-"-prefixed) names of vCard properties already consumed by one of this
     * adapter's other getX()/setX() methods. Anything on the vCard whose name (after
     * stripping a leading "X-") is not in this list is unmapped by this adapter and is instead
     * preserved verbatim via getUnmappedProperties()/setUnmappedProperties(), so that custom
     * properties added by 3rd-party CardDAV clients are not silently dropped on JMAP read.
     *
     * @var string[]
     */
    protected const KNOWN_VCARD_PROPERTIES = [
        'VERSION', 'N', 'FN', 'UID', 'REV', 'KIND', 'NICKNAME', 'ORG', 'TITLE', 'ROLE', 'NOTE',
        'EMAIL', 'TEL', 'LANG', 'LANGUAGE', 'KEY', 'ADR', 'BDAY', 'RELATED', 'CATEGORIES',
        'PHOTO', 'LOGO', 'SOUND', 'URL', 'CALURI', 'CALADRURI', 'FBURL', 'MEMBER', 'GENDER',
        'GRAMGENDER', 'ANNIVERSARY', 'SOURCE', 'IMPP', 'GEO', 'CONTACT-URI', 'SOCIALPROFILE',
        'ORG-DIRECTORY', 'PRODID', 'TZ', 'DEATHDATE', 'DEATHPLACE', 'BIRTHPLACE', 'AUTHOR',
        'AUTHOR-NAME', 'JSCOMPS', 'PRONOUNS', 'HOBBY', 'INTEREST', 'EXPERTISE',
    ];

    /** @var bool When true, plain text birth/death places are kept as a full address string. */
    protected $placeTextAsFullAddress = true;

    /** @var bool When true, vCard ANNIVERSARY is treated as a wedding anniversary. */
    protected $mapVcardAnniversaryToWedding = true;

    protected $addressBookId = null;

    /**
     * @var string|null Config option that determines the behavior of the adapter when encountering 'broken'
     * vCards. Possible values are:
     * * 'strict' - Any vCard that cannot be parsed will be logged -,
     * * 'ignoreInvalidLines' - Invalid lines in a vCard will be skipped - or
     * * 'ignoreInvalidCards'. - Invalid vCards, which cannot be read after skipping invalid lines are skipped -
     *
     * Default behavior is 'strict'.
     */
    protected $parsingConfig;

    /**
     * @var bool|null Config option that determines if 'broken' vCards are dumped into the log or not.
     * Default behavior is 'false'
     */
    protected $dumpInvalidVCards;

    /**
     * Constructor of this class
     *
     * Initializes the $vCard property of this class to a new VCard() object
     *
     * @param null|string $parsingConfig Determines which behavior is expected when
     * encountering ParseExceptions while reading vCards. 'strict' will not change
     * anything about the parsing method. 'ignoreInvalidLines' will read the card
     * again after it has failed for the first time, ignoring any lines that the reader
     * does not recognise. 'IgnoreInvalidCards' will retry as well, but simply not map
     * the card if the exception persists after re-trying.
     *
     * @param null|bool $dumpInvalidVCards Determines whether a vCard that causes a
     * ParsException to be thrown gets dumped into the logs.
     */
    public function __construct($parsingConfig = 'strict', $dumpInvalidVCards = false)
    {
        $this->vCard = new VObject\Component\VCard();
        $this->logger = Logger::getInstance();
        $this->parsingConfig = $parsingConfig;
        $this->dumpInvalidVCards = $dumpInvalidVCards;

        $this->logger->info(
            "Using RFC 9555 compliant adapter with config: 'vCardParsing' => '"
            . $this->parsingConfig
            . "', 'dumpInvalidVCards' => "
            . ($this->dumpInvalidVCards ? "true" : "false")
            . "."
        );
    }

    /**
     * Reset the content in the adapter.
     */
    public function reset()
    {
        $this->vCard = new VObject\Component\VCard();
        $this->rawVCard = null;
        $this->oxpProperties = array();
        $this->vCardChildren = array();
    }

    /**
     * Return the contents of this adapter as a hash.
     *
     * Right now there are two properties:
     * * "vCard": The serialized vCard is a single property of this hash
     * * "oxpProperties": properties not present in the vCard like addressBookId
     *
     * @return array The hash representation of the adapter
     */
    public function getAsHash()
    {
        return array(
            'vCard' => $this->getVCard(),
            'oxpProperties' => array(
                'addressBookId' => $this->addressBookId,
            ),
        );
    }

    /**
     * Set vCard and oxpProperties from a hash
     */
    public function setFromHash($cHash)
    {
        $this->setVCard($cHash["vCard"]);

        if (!array_key_exists('oxpProperties', $cHash)) {
            return;
        }

        if (array_key_exists('addressBookId', $cHash["oxpProperties"])) {
            $this->oxpProperties["addressBookId"] = $cHash["oxpProperties"]["addressBookId"];
        }
    }

    /**
     * Getter for this class' $vCard property
     *
     * Obtain the vCard object represented in this adapter
     *
     * @return string The vCard of the adapter, serialized as string
     */
    public function getVCard()
    {
        if (!AdapterUtil::isSetNotNullAndNotEmpty($this->vCard)) {
            return null;
        }
        return $this->vCard->serialize();
    }

    /**
     * Setter for this class' $vCard property
     *
     * Set the vCard object represented in this adapter
     *
     * @param string $vCardString The vCard string used to initialize the vCard object of this adapter
     */
    public function setVCard($vCardString)
    {
        $this->rawVCard = $vCardString;

        try {
            $this->vCard = VObject\Reader::read($vCardString);
        } catch (ParseException $e) {
            $this->setBrokenVCard($vCardString, $e);
        }

        if (is_null($this->vCard)) {
            return;
        }

        foreach ($this->vCard->children() as $vCardChild) {
            $this->vCardChildren[] = $vCardChild->name;
        }
    }

    /**
     * Preserve any vCard property that none of this adapter's other getX() methods understand
     * (e.g. a fully custom property added by a 3rd-party CardDAV client, like
     * "X-RANDOMCLIENT-CUSTOMFIELD") by stashing it, verbatim, as a generic custom property on
     * the JMAP ContactCard under the "vCardProps" key. Without this, such properties are
     * silently dropped during the vCard -> JSContact conversion, even though the raw CardDAV
     * data on the server still has them.
     *
     * @param ContactCard $card
     */
    public function getUnmappedProperties(ContactCard $card)
    {
        if (is_null($this->vCard)) {
            return;
        }

        $unmapped = [];

        foreach ($this->vCard->children() as $prop) {
            $name = $prop->name;
            $baseName = strpos($name, 'X-') === 0 ? substr($name, 2) : $name;

            if (in_array($baseName, self::KNOWN_VCARD_PROPERTIES, true)) {
                continue;
            }

            $parameters = [];
            foreach ($prop->parameters() as $param) {
                $parameters[$param->name] = (string) $param->getValue();
            }

            $unmapped[] = [
                'name' => $name,
                'parameters' => $parameters,
                'value' => (string) $prop,
            ];
        }

        if (!empty($unmapped)) {
            $card->setProperty('vCardProps', $unmapped);
        }
    }

    /**
     * Writes back any vCard properties that were preserved by getUnmappedProperties() on read,
     * so that fully custom 3rd-party CardDAV properties survive a JMAP round-trip.
     *
     * @param ContactCard $card
     */
    public function setUnmappedProperties(ContactCard $card)
    {
        $unmapped = $card->getProperty('vCardProps');

        if (!is_array($unmapped)) {
            return;
        }

        foreach ($unmapped as $entry) {
            // Custom/vendor properties round-trip through generic JSON decoding, so nested
            // entries may arrive as stdClass instead of an associative array.
            $entry = (array) $entry;

            if (!isset($entry['name'])) {
                continue;
            }

            $parameters = isset($entry['parameters']) ? (array) $entry['parameters'] : [];

            $this->vCard->add($entry['name'], $entry['value'] ?? '', $parameters);
        }
    }

    /**
     * Enter this method when reading a vCard string throws a ParseException.
     * In here, the exception is handled depending on what $parsingConfig is
     * set to.
     * If it is:
     *
     * * 'strict', it is re-thrown
     * * 'ignoreInvalidLines', it is retried with 'OPTION_IGNORE_INVALID_LINES'.
     * * 'ignoreInvalidVCards', it is retried and skipped if an error still persists.
     *
     * @param string $vCardString A broken vCard represented as a string.
     *
     * @param ParseException $e The exception thrown from the first try of running
     * VObject\Reader::read() without 'OPTION_IGNORE_INVALID_LINES'.
     */
    protected function setBrokenVCard($vCardString, $e)
    {
        switch ($this->parsingConfig) {
            case 'strict':
                $this->handleVCardDump($vCardString);
                throw $e;
                break;
            case 'ignoreInvalidLines':
                try {
                    $this->vCard = VObject\Reader::read(
                        $vCardString,
                        VObject\Reader::OPTION_IGNORE_INVALID_LINES
                    );
                } catch (VObject\ParseException $p) {
                    $this->handleVCardDump($vCardString);
                    throw $p;
                }
                break;

            case 'ignoreInvalidVCards':
                try {
                    $this->vCard = VObject\Reader::read(
                        $vCardString,
                        VObject\Reader::OPTION_IGNORE_INVALID_LINES
                    );
                } catch (ParseException $e) {
                    $this->handleVCardDump($vCardString);
                    $this->vCard = null;
                }
                break;

            default:
                $this->handleVCardDump($vCardString);
                throw $e;
                break;
        }
    }

    public function getAddressBookId(ContactCard $card)
    {
        if (!array_key_exists('addressBookId', $this->oxpProperties)) {
            $this->logger->warning(
                "addressBookId does not exist for card " . $card->getUid()
            );
            return null;
        }

        return $this->oxpProperties['addressBookId'];
    }

    public function setAddressBookId($addressBookId)
    {
        $this->oxpProperties["addressBookId"] = $addressBookId;
    }

    /**
     * If $dumpInvalidVCards is set to true, the vCard string is dumped using the logger.
     *
     * @param string $vCardString vCard to be dumped.
     */
    protected function handleVCardDump($vCardString)
    {
        if (!$this->dumpInvalidVCards) {
            return;
        }

        $this->logger->warning("Dumping vCard:\n$vCardString");
    }

    /**
     * Writes a vCard property, removing any existing copies of it first so there's never more than one.
     *
     * @param string $name
     * @param mixed  $value
     * @param array  $params
     */
    protected function addSingleProperty($name, $value, array $params = array())
    {
        if (isset($this->vCard->{$name})) {
            foreach ($this->vCard->{$name} as $prop) {
                $this->vCard->remove($prop);
            }
        }

        $this->vCard->add($name, $value, $params);
    }

    /**
     * Returns all non-empty values for a repeatable vCard property as an array.
     *
     * @param string $name
     * @return array<int, string>
     */
    protected function getPropertyValues($name)
    {
        $result = array();
        $props = $this->vCard->{$name};

        if (!AdapterUtil::isSetAndNotNull($props) || empty($props)) {
            return $result;
        }

        foreach ($props as $prop) {
            $value = trim((string) $prop);
            if ($value !== '') {
                $result[] = $value;
            }
        }

        return $result;
    }

    /**
     * Returns the value of a single-valued vCard property as a trimmed string, or null if absent or empty.
     *
     * @param string $name
     * @return string|null
     */
    protected function getSinglePropertyValue($name)
    {
        $prop = $this->vCard->{$name};
        if (!AdapterUtil::isSetAndNotNull($prop)) {
            return null;
        }

        $value = trim((string) $prop);
        return $value === '' ? null : $value;
    }

    /**
     * Writes the five standard name components to the vCard N property.
     * Any component that is null or empty is written as an empty string.
     *
     * @param string|null $lastName
     * @param string|null $firstName
     * @param string|null $middleName
     * @param string|null $prefix
     * @param string|null $suffix
     */
    protected function setN($lastName, $firstName, $middleName, $prefix, $suffix)
    {
        $lastName   = AdapterUtil::isSetAndNotNull($lastName)   && $lastName   !== '' ? $lastName   : '';
        $firstName  = AdapterUtil::isSetAndNotNull($firstName)  && $firstName  !== '' ? $firstName  : '';
        $middleName = AdapterUtil::isSetAndNotNull($middleName) && $middleName !== '' ? $middleName : '';
        $prefix     = AdapterUtil::isSetAndNotNull($prefix)     && $prefix     !== '' ? $prefix     : '';
        $suffix     = AdapterUtil::isSetAndNotNull($suffix)     && $suffix     !== '' ? $suffix     : '';

        $this->addSingleProperty('N', array($lastName, $firstName, $middleName, $prefix, $suffix));
    }

    /**
     * Returns the given (first) name from the vCard N property, or null if not set.
     *
     * @return string|null
     */
    protected function getFirstName()
    {
        $n = $this->vCard->N;
        if (AdapterUtil::isSetAndNotNull($n)) {
            $parts = $n->getParts();
            return isset($parts[1]) ? $parts[1] : null;
        }
        return null;
    }

    /**
     * Returns the family (last) name from the vCard N property, or null if not set.
     *
     * @return string|null
     */
    protected function getLastName()
    {
        $n = $this->vCard->N;
        if (AdapterUtil::isSetAndNotNull($n)) {
            $parts = $n->getParts();
            return isset($parts[0]) ? $parts[0] : null;
        }
        return null;
    }

    /**
     * Returns the middle name from the vCard N property, or null if absent or empty.
     *
     * @return string|null
     */
    protected function getMiddlename()
    {
        $n = $this->vCard->N;
        if (AdapterUtil::isSetAndNotNull($n)) {
            $parts = $n->getParts();
            if (isset($parts[2])) {
                $middle = $parts[2];
                if (AdapterUtil::isSetAndNotNull($middle) && $middle !== '') {
                    return $middle;
                }
            }
        }
        return null;
    }

    /**
     * Returns the honorific prefix (e.g. "Dr.", "Mr.") from the vCard N property, or null.
     *
     * @return string|null
     */
    protected function getPrefix()
    {
        $n = $this->vCard->N;
        if (AdapterUtil::isSetAndNotNull($n)) {
            $parts = $n->getParts();
            return isset($parts[3]) ? $parts[3] : null;
        }
        return null;
    }

    /**
     * Returns the honorific suffix (e.g. "Jr.", "PhD") from the vCard N property, or null.
     *
     * @return string|null
     */
    protected function getSuffix()
    {
        $n = $this->vCard->N;
        if (AdapterUtil::isSetAndNotNull($n)) {
            $parts = $n->getParts();
            return isset($parts[4]) ? $parts[4] : null;
        }
        return null;
    }

    /**
     * Writes the display name to the vCard FN property if the value is non-empty.
     *
     * @param string $displayname
     */
    protected function setDisplayname($displayname)
    {
        if (AdapterUtil::isSetAndNotNull($displayname) && $displayname !== '') {
            $this->addSingleProperty('FN', $displayname);
        }
    }

    /**
     * Returns the display name from the vCard FN property, or null if absent.
     *
     * @return string|null
     */
    protected function getDisplayname()
    {
        $fn = $this->vCard->FN;
        if (AdapterUtil::isSetAndNotNull($fn) && !empty($fn)) {
            return (string) $fn;
        }
        return null;
    }

    /**
     * This function maps the "uid" JSContact property to the UID vCard property
     *
     * @param ContactCard $card
     */
    public function setUid(ContactCard $card)
    {
        $uid = $card->getUid();

        if (!isset($uid) || empty($uid)) {
            return;
        }

        $this->addSingleProperty('UID', $uid);
    }

    /**
     * This function maps the vCard "UID" property to the ContactCard.
     *
     * @param ContactCard $card
     */
    public function getUid(ContactCard $card)
    {
        $vCardUidProperty = $this->vCard->UID;

        if (AdapterUtil::isSetAndNotNull($vCardUidProperty)) {
            $vCardUidPropertyValue = trim((string) $vCardUidProperty);
            if (Util::isNonEmptyString($vCardUidPropertyValue)) {
                $card->setUid($vCardUidPropertyValue);
                return;
            }
        }

        $card->setUid(null);
    }

    /**
     * Writes the ContactCard's last-modified timestamp to the vCard REV property.
     *
     * @param ContactCard $card
     */
    public function setUpdated(ContactCard $card)
    {
        $updated = $card->getUpdated();
        $vRev = Util::parseDateTimeToVcardTimestamp($updated);
        if ($vRev !== null) {
            $this->addSingleProperty('REV', $vRev);
        }
    }

    /**
     * Reads the vCard REV timestamp and stores it as the ContactCard's updated date.
     *
     * @param ContactCard $card
     */
    public function getUpdated(ContactCard $card)
    {
        $rev = $this->vCard->REV;
        if (!AdapterUtil::isSetAndNotNull($rev)) {
            return;
        }

        $value = trim((string) $rev);
        $parsed = Util::parseTimestampDateTime($value);
        if ($parsed !== null) {
            $card->setUpdated($parsed);
        }
    }

    /**
     * Writes the ContactCard creation timestamp to the vCard CREATED property.
     *
     * @param ContactCard $card
     */
    public function setCreated(ContactCard $card)
    {
        $created = $card->getCreated();
        $vCreated = Util::parseDateTimeToVcardTimestamp($created);
        if ($vCreated !== null) {
            $this->addSingleProperty('CREATED', $vCreated);
        }
    }

    /**
     * Reads the vCard CREATED timestamp and stores it on the ContactCard.
     *
     * @param ContactCard $card
     */
    public function getCreated(ContactCard $card)
    {
        $created = $this->vCard->__get('CREATED');
        if (!AdapterUtil::isSetAndNotNull($created)) {
            return;
        }

        $value = trim((string) $created);
        if ($value === '') {
            return;
        }

        $parsed = Util::parseTimestampDateTime($value);
        if ($parsed !== null) {
            $card->setCreated($parsed);
        }
    }

    /**
     * Writes the ContactCard product ID to the vCard PRODID property.
     *
     * @param ContactCard $card
     */
    public function setProdId(ContactCard $card)
    {
        $prodId = $card->getProdId();
        if (is_string($prodId) && $prodId !== '') {
            $this->addSingleProperty('PRODID', $prodId);
        }
    }

    /**
     * Reads the vCard PRODID and stores it on the ContactCard.
     *
     * @param ContactCard $card
     */
    public function getProdId(ContactCard $card)
    {
        $value = $this->getSinglePropertyValue('PRODID');
        if ($value !== null) {
            $card->setProdId($value);
        }
    }

    /**
     * Writes the contact kind to the vCard KIND property.
     * If the card has members, KIND is always forced to "group".
     *
     * @param ContactCard $card
     */
    public function setKind(ContactCard $card)
    {
        $members = $card->getMembers();
        if (is_array($members) && !empty($members)) {
            $this->addSingleProperty('KIND', 'group');
            return;
        }

        $kind = $card->getKind();
        if (is_string($kind) && $kind !== '') {
            $this->addSingleProperty('KIND', $kind);
        }
    }

    /**
     * Reads the vCard KIND and stores it on the ContactCard.
     * Skips "group" since group membership is handled separately.
     *
     * @param ContactCard $card
     */
    public function getKind(ContactCard $card)
    {
        $kind = $this->vCard->KIND;
        if (!AdapterUtil::isSetAndNotNull($kind)) {
            return;
        }

        $value = trim((string) $kind);
        if ($value !== '' && $value !== 'group') {
            $card->setKind($value);
        }
    }

    /**
     * Writes the ContactCard language to the vCard LANGUAGE property.
     *
     * @param ContactCard $card
     */
    public function setLanguage(ContactCard $card)
    {
        $language = $card->getLanguage();
        if (is_string($language) && $language !== '') {
            $this->addSingleProperty('LANGUAGE', $language);
        }
    }

    /**
     * Reads the vCard LANGUAGE and stores it on the ContactCard.
     *
     * @param ContactCard $card
     */
    public function getLanguage(ContactCard $card)
    {
        $value = $this->getSinglePropertyValue('LANGUAGE');
        if ($value !== null) {
            $card->setLanguage($value);
        }
    }

    /**
     * Writes N property with JSCOMPS parameter reconstructed from ordered components.
     *
     * @param Name $name
     * @param array $components
     */
    protected function setNameWithJscomps($name, $components)
    {
        $kindToPosition = Util::getNameKindToPositionMap();
        $defaultSep = '';

        if (method_exists($name, 'getDefaultSeparator')) {
            $sep = $name->getDefaultSeparator();
            if ($sep !== null && $sep !== '') {
                $defaultSep = $sep;
            }
        }

        list($parts, $jscompsValue) = Util::buildJscompsData(
            $components,
            $kindToPosition,
            $defaultSep,
            8
        );

        $params = array('JSCOMPS' => $jscompsValue);
        $this->addSingleProperty('N', $parts, $params);
    }

    /**
     * Writes the vCard N property from the name components on the ContactCard.
     *
     * @param ContactCard $card
     */
    public function setName(ContactCard $card)
    {
        $name = $card->getName();
        if (!($name instanceof Name)) {
            return;
        }

        $components = $name->getComponents();
        if (!is_array($components) || empty($components)) {
            return;
        }

        $isOrdered = method_exists($name, 'getIsOrdered') ? $name->getIsOrdered() : false;

        if ($isOrdered) {
            $this->setNameWithJscomps($name, $components);
            return;
        }

        $kindMap = array(
            'surname' => null,
            'given' => null,
            'given2' => null,
            'title' => null,
            'credential' => null
        );

        foreach ($components as $component) {
            $kind = $component->getKind();
            if (array_key_exists($kind, $kindMap)) {
                $kindMap[$kind] = $component->getValue();
            }
        }

        $this->setN(
            $kindMap['surname'],
            $kindMap['given'],
            $kindMap['given2'],
            $kindMap['title'],
            $kindMap['credential']
        );
    }

    /**
     * Writes the phonetic given and surname as X-PHONETIC-FIRST-NAME and X-PHONETIC-LAST-NAME,
     * matching how Nextcloud's own Contacts app stores "Phonetic first/last name".
     *
     * @param ContactCard $card
     */
    public function setPhoneticNames(ContactCard $card)
    {
        $name = $card->getName();
        if (!($name instanceof Name)) {
            return;
        }

        $components = $name->getComponents();
        if (!is_array($components)) {
            return;
        }

        foreach ($components as $component) {
            $phonetic = $component->getPhonetic();
            if ($phonetic === null || $phonetic === '') {
                continue;
            }

            if ($component->getKind() === 'given') {
                $this->vCard->add('X-PHONETIC-FIRST-NAME', $phonetic);
            } elseif ($component->getKind() === 'surname') {
                $this->vCard->add('X-PHONETIC-LAST-NAME', $phonetic);
            }
        }
    }

    /**
     * Reads X-PHONETIC-FIRST-NAME and X-PHONETIC-LAST-NAME and stores them on the matching
     * given/surname NameComponent already set on the ContactCard by getName().
     *
     * @param ContactCard $card
     */
    public function getPhoneticNames(ContactCard $card)
    {
        $phoneticFirst = $this->vCard->__get('X-PHONETIC-FIRST-NAME');
        $phoneticLast = $this->vCard->__get('X-PHONETIC-LAST-NAME');

        if (!AdapterUtil::isSetAndNotNull($phoneticFirst) && !AdapterUtil::isSetAndNotNull($phoneticLast)) {
            return;
        }

        $name = $card->getName();
        if (!($name instanceof Name)) {
            return;
        }

        $components = $name->getComponents();
        if (!is_array($components)) {
            return;
        }

        foreach ($components as $component) {
            if (AdapterUtil::isSetAndNotNull($phoneticFirst) && $component->getKind() === 'given') {
                $component->setPhonetic((string) $phoneticFirst);
            } elseif (AdapterUtil::isSetAndNotNull($phoneticLast) && $component->getKind() === 'surname') {
                $component->setPhonetic((string) $phoneticLast);
            }
        }

        $name->setComponents($components);
        $card->setName($name);
    }

    /**
     * Writes the vCard FN from name.full on the ContactCard.
     * Falls back to joining given, middle, and surname if name.full is empty.
     *
     * @param ContactCard $card
     */
    public function setFn(ContactCard $card)
    {
        $name = $card->getName();
        $full = ($name instanceof Name) ? $name->getFull() : null;

        if ($full === null || $full === '') {
            $full = $this->buildFullNameFromComponents($name);
        }

        if ($full !== null && $full !== '') {
            $this->setDisplayname($full);
        }
    }

    /**
     * Build a full name string from name components.
     *
     * @param Name|null $name
     * @return string|null
     */
    protected function buildFullNameFromComponents($name)
    {
        if (!($name instanceof Name)) {
            return null;
        }

        $components = $name->getComponents();
        if (!is_array($components)) {
            return null;
        }

        $parts = array();
        foreach ($components as $component) {
            $kind = $component->getKind();
            $value = $component->getValue();
            if (($kind === 'given' || $kind === 'given2' || $kind === 'surname') && $value !== null && $value !== '') {
                $parts[] = $value;
            }
        }

        return empty($parts) ? null : implode(' ', $parts);
    }

    /**
     * This function maps the vCard "N" property to the JSContact "name" property
     *
     * @param ContactCard $card
     */
    public function getName(ContactCard $card)
    {
        $n = $this->vCard->N;
        $name = new Name();

        $fn = $this->getDisplayname();
        if ($fn !== null && $fn !== '') {
            $name->setFull($fn);
        }

        // Check if JSCOMPS is present - if so, parse it to get the correct order
        $hasJscomps = AdapterUtil::isSetAndNotNull($n) && isset($n['JSCOMPS']);

        if ($hasJscomps) {
            $jscompsValue = (string) $n['JSCOMPS'];
            $parts = $n->getParts();
            $positionToKind = Util::getNamePositionToKindMap();

            $components = Util::parseJscompsData(
                $jscompsValue,
                $parts,
                $positionToKind,
                'OpenXPort\\Jmap\\JSContact\\NameComponent'
            );

            if (!empty($components)) {
                $name->setComponents($components);
                $name->setIsOrdered(true);

                $defaultSep = Util::getDefaultSeparatorFromJscomps($jscompsValue);
                if ($defaultSep !== null) {
                    $name->setDefaultSeparator($defaultSep);
                }
            }
        } else {
            $componentMap = array(
                'title' => $this->getPrefix(),
                'given' => $this->getFirstName(),
                'given2' => $this->getMiddlename(),
                'surname' => $this->getLastName(),
                'credential' => $this->getSuffix()
            );

            $components = array();
            foreach ($componentMap as $kind => $value) {
                if ($value !== null && $value !== '') {
                    $c = new NameComponent();
                    $c->setKind($kind);
                    $c->setValue($value);
                    $components[] = $c;
                }
            }

            if (!empty($components)) {
                $name->setComponents($components);
                $name->setIsOrdered(false);
            }
        }

        $card->setName($name);
    }

    /**
     * This function maps the JSContact "nicknames" property to the vCard NICKNAME property
     *
     * @param ContactCard $card
     */
    public function setNickname(ContactCard $card)
    {
        $nicks = $card->getNicknames();
        if (!is_array($nicks) || empty($nicks)) {
            return;
        }

        foreach ($nicks as $id => $nick) {
            if (!($nick instanceof Nickname)) {
                continue;
            }

            $name = $nick->getName();
            if (is_string($name) && $name !== '') {
                $params = array();
                $params = Util::addPropIdParam($params, $id);
                $params = $this->restoreVcardParams($card, 'NICKNAME', $id, $params);
                $this->vCard->add('NICKNAME', $name, $params);
            }
        }
    }

    /**
     * This function maps the vCard "NICKNAME" property to the JSContact "nicknames" property
     *
     * @param ContactCard $card
     */
    public function getNickname(ContactCard $card)
    {
        $vNicknames = $this->vCard->NICKNAME;
        if (!AdapterUtil::isSetAndNotNull($vNicknames) || empty($vNicknames)) {
            return;
        }

        $map = array();
        $i   = 1;

        foreach ($vNicknames as $prop) {
            $nickname = trim((string) $prop);
            if ($nickname === '') {
                continue;
            }

            $nickObj = new Nickname();
            $nickObj->setName($nickname);

            $key = Util::getPropId($prop);
            if ($key === null) {
                $key = md5($nickname);
                if (isset($map[$key])) {
                    $key = 'n' . $i++;
                }
            }

            $this->preserveVcardParams($card, 'NICKNAME', $key, $prop);
            $map[$key] = $nickObj;
        }

        if (!empty($map)) {
            $card->setNicknames($map);
        }
    }

    /**
     * Writes the grammatical gender to the vCard GRAMGENDER property in uppercase.
     *
     * @param ContactCard $card
     */
    public function setGramGender(ContactCard $card)
    {
        $speakToAs = $card->getSpeakToAs();
        if (!is_object($speakToAs)) {
            return;
        }

        $gender = $speakToAs->getGrammaticalGender();
        if ($gender !== null && $gender !== '') {
            $this->addSingleProperty('GRAMGENDER', strtoupper($gender));
        }
    }

    /**
     * Reads the vCard GRAMGENDER property and stores it on the ContactCard in lowercase.
     * Falls back to the legacy GENDER property (vCard v3/v4) if GRAMGENDER is absent,
     * mapping M/F/N/O to the closest JSContact grammatical gender value.
     *
     * @param ContactCard $card
     */
    public function getGramGender(ContactCard $card)
    {
        $gramGender = $this->vCard->__get('GRAMGENDER');
        if (AdapterUtil::isSetAndNotNull($gramGender)) {
            $value = strtolower(trim((string) $gramGender));
            if ($value !== '') {
                $this->applyGrammaticalGenderToCard($card, $value);
                return;
            }
        }

        $gender = $this->vCard->__get('GENDER');
        if (!AdapterUtil::isSetAndNotNull($gender)) {
            return;
        }

        $raw   = trim((string) $gender);
        $parts = explode(';', $raw, 2);
        $sex   = trim($parts[0]);

        $mapped = Util::mapGenderToGrammatical($sex);
        if ($mapped !== null) {
            $this->applyGrammaticalGenderToCard($card, $mapped);
        }
    }

    /**
     * Sets grammaticalGender on the card's SpeakToAs object.
     *
     * @param ContactCard $card
     * @param string      $value  Lowercase JSContact gender value.
     */
    private function applyGrammaticalGenderToCard(ContactCard $card, $value)
    {
        $speakToAs = $card->getSpeakToAs();
        if (!is_object($speakToAs)) {
            $speakToAs = new SpeakToAs();
        }

        if ($speakToAs) {
            $speakToAs->setGrammaticalGender($value);
            $card->setSpeakToAs($speakToAs);
        }
    }

    /**
     * Writes each set of pronouns from the ContactCard as a vCard PRONOUNS property.
     *
     * @param ContactCard $card
     */
    public function setPronouns(ContactCard $card)
    {
        $speakToAs = $card->getSpeakToAs();
        if (!is_object($speakToAs)) {
            return;
        }

        $pronouns = $speakToAs->getPronouns();
        if (!is_array($pronouns) || empty($pronouns)) {
            return;
        }

        foreach ($pronouns as $id => $pronounObj) {
            if (!is_object($pronounObj)) {
                continue;
            }

            $value = $pronounObj->getPronouns();
            if (!is_string($value) || $value === '') {
                continue;
            }

            $params = array();
            if (method_exists($pronounObj, 'getPref') && method_exists($pronounObj, 'getContexts')) {
                $params = Util::buildContextPrefParams($pronounObj);
            } else {
                $pref = Util::prefToVcardParam($pronounObj);
                if ($pref !== null) {
                    $params['PREF'] = $pref;
                }
            }
            $params = Util::addPropIdParam($params, $id);
            $params = $this->restoreVcardParams($card, 'PRONOUNS', $id, $params);

            $this->vCard->add('PRONOUNS', $value, $params);
        }
    }

    /**
     * Reads all vCard PRONOUNS properties and stores them on the ContactCard.
     *
     * @param ContactCard $card
     */
    public function getPronouns(ContactCard $card)
    {
        $vPronouns = $this->vCard->__get('PRONOUNS');
        if (!AdapterUtil::isSetAndNotNull($vPronouns) || empty($vPronouns)) {
            return;
        }

        $map = array();
        $idx = 1;

        foreach ($vPronouns as $prop) {
            $value = trim((string) $prop);
            if ($value === '') {
                continue;
            }

            $pronounObj = new Pronouns($value);

            if (!$pronounObj) {
                continue;
            }

            $pronounObj->setPronouns($value);
            Util::applyCommonContextAndPref($pronounObj, $prop);

            $key = Util::getMapKeyFromPropValue($prop, $value, 'pr', $idx, $map);
            $this->preserveVcardParams($card, 'PRONOUNS', $key, $prop);
            $map[$key] = $pronounObj;
        }

        if (!empty($map)) {
            $speakToAs = $card->getSpeakToAs();
            if (!is_object($speakToAs)) {
                $speakToAs = new SpeakToAs();
            }

            if ($speakToAs) {
                $speakToAs->setPronouns($map);
                $card->setSpeakToAs($speakToAs);
            }
        }
    }

    /**
     * This function maps the JSContact "organizations" property to the vCard ORG property
     *
     * @param ContactCard $card
     */
    public function setOrganizations(ContactCard $card)
    {
        $orgs = $card->getOrganizations();
        if (!is_array($orgs) || empty($orgs)) {
            return;
        }

        foreach ($orgs as $id => $org) {
            if (!($org instanceof Organization)) {
                continue;
            }

            $name  = $org->getName();
            $units = array();

            $u = $org->getUnits();
            if (is_array($u)) {
                foreach ($u as $unitObj) {
                    if (is_object($unitObj)) {
                        $unitName = $unitObj->getName();
                        if (is_string($unitName) && $unitName !== '') {
                            $units[] = $unitName;
                        }
                    } elseif (is_string($unitObj) && $unitObj !== '') {
                        $units[] = $unitObj;
                    }
                }
            }

            $parts = array_merge(array($name), $units);

            $params = array();
            $types = Util::contextsToVcardTypeParam($org);
            if (!empty($types)) {
                $params['TYPE'] = $types;
            }

            $params = Util::addPropIdParam($params, $id);
            $params = $this->restoreVcardParams($card, 'ORG', $id, $params);
            $this->vCard->add('ORG', $parts, $params);
        }
    }

    /**
     * This function maps the vCard "ORG" property to the JSContact "organizations" property
     *
     * @param ContactCard $card
     */
    public function getOrganizations(ContactCard $card)
    {
        $vOrgs = $this->vCard->ORG;
        if (!AdapterUtil::isSetAndNotNull($vOrgs) || empty($vOrgs)) {
            return;
        }

        $map = array();
        $idx = 1;

        foreach ($vOrgs as $vOrg) {
            if (!($vOrg instanceof Property)) {
                continue;
            }
            $parts = $vOrg->getParts();
            if (!is_array($parts) || empty($parts)) {
                $raw = trim((string) $vOrg);
                if ($raw === '') {
                    continue;
                }
                $parts = array($raw);
            }

            $org = new Organization();
            $org->setName(isset($parts[0]) ? (string) $parts[0] : '');

            $units = array();
            for ($i = 1; $i < count($parts); $i++) {
                $u = (string) $parts[$i];
                if ($u !== '') {
                    $units[] = new OrgUnit($u);
                }
            }
            if (!empty($units)) {
                $org->setUnits($units);
            }

            Util::applyCommonContextAndPref($org, $vOrg);

            $valueForKey = implode(';', $parts);
            $key = Util::getMapKeyFromPropValue($vOrg, $valueForKey, 'o', $idx, $map);
            $this->preserveVcardParams($card, 'ORG', $key, $vOrg);
            $map[$key] = $org;
        }

        if (!empty($map)) {
            $card->setOrganizations($map);
        }
    }

    /**
     * This function maps the JSContact "titles" property to the vCard TITLE or ROLE property
     *
     * @param ContactCard $card
     */
    public function setTitles(ContactCard $card)
    {
        $titles = $card->getTitles();
        if (!is_array($titles) || empty($titles)) {
            return;
        }

        foreach ($titles as $id => $titleObj) {
            if (!($titleObj instanceof Title)) {
                continue;
            }

            $kind = $titleObj->getKind();
            $name = $titleObj->getName();

            if ($name === null || $name === '') {
                continue;
            }

            $params = array();
            $params = Util::addPropIdParam($params, $id);

            if ($kind === 'role') {
                $params = $this->restoreVcardParams($card, 'ROLE', $id, $params);
                $this->vCard->add('ROLE', $name, $params);
            } else {
                $params = $this->restoreVcardParams($card, 'TITLE', $id, $params);
                $this->vCard->add('TITLE', $name, $params);
            }
        }
    }

    /**
     * This function maps the vCard "TITLE" and "ROLE" properties to the JSContact "titles" property
     *
     * @param ContactCard $card
     */
    public function getTitles(ContactCard $card)
    {
        $map = array();
        $idx = 1;

        $vTitles = $this->vCard->TITLE;
        if (AdapterUtil::isSetAndNotNull($vTitles) && !empty($vTitles)) {
            foreach ($vTitles as $vTitle) {
                $name = trim((string) $vTitle);
                if ($name === '') {
                    continue;
                }
                $t = new Title();
                $t->setKind('title');
                $t->setName($name);
                $key = Util::getMapKeyFromPropValue($vTitle, $name, 't', $idx, $map);
                $this->preserveVcardParams($card, 'TITLE', $key, $vTitle);
                $map[$key] = $t;
            }
        }

        $vRoles = $this->vCard->ROLE;
        if (AdapterUtil::isSetAndNotNull($vRoles) && !empty($vRoles)) {
            foreach ($vRoles as $vRole) {
                $name = trim((string) $vRole);
                if ($name === '') {
                    continue;
                }
                $t = new Title();
                $t->setKind('role');
                $t->setName($name);
                $key = Util::getMapKeyFromPropValue($vRole, $name, 't', $idx, $map);
                $this->preserveVcardParams($card, 'ROLE', $key, $vRole);
                $map[$key] = $t;
            }
        }

        if (!empty($map)) {
            $card->setTitles($map);
        }
    }

    /**
     * This function maps the JSContact "notes" property to the vCard NOTE property
     *
     * @param ContactCard $card
     */
    public function setNotes(ContactCard $card)
    {
        $notes = $card->getNoteObjects();
        if (!is_array($notes) || empty($notes)) {
            return;
        }

        foreach ($notes as $id => $note) {
            if (!($note instanceof Note)) {
                continue;
            }

            $text = $note->getNote();
            if (is_string($text) && $text !== '') {
                $params = array();

                $created = $note->getCreated();
                if ($created !== null) {
                    $params['CREATED'] = Util::parseDateTimeToVcardTimestamp($created);
                }

                $author = $note->getAuthor();
                if (is_object($author)) {
                    $authorName = $author->getName();
                    if ($authorName !== null) {
                        $params['AUTHOR-NAME'] = $authorName;
                    }
                    $authorUri = $author->getUri();
                    if ($authorUri !== null) {
                        $params['AUTHOR'] = $authorUri;
                    }
                }
                $params = Util::addPropIdParam($params, $id);
                $params = $this->restoreVcardParams($card, 'NOTE', $id, $params);
                $this->vCard->add('NOTE', $text, $params);
            }
        }
    }

    /**
     * This function maps the vCard "NOTE" property to the JSContact "notes" property
     *
     * @param ContactCard $card
     */
    public function getNotes(ContactCard $card)
    {
        $vNotes = $this->vCard->NOTE;
        if (!AdapterUtil::isSetAndNotNull($vNotes) || empty($vNotes)) {
            return;
        }

        $map = array();
        $i   = 1;

        foreach ($vNotes as $prop) {
            $noteText = trim((string) $prop);
            if ($noteText === '') {
                continue;
            }

            $note = new Note();
            $note->setNote($noteText);

            if (isset($prop['CREATED'])) {
                $created = Util::parseTimestampDateTime((string) $prop['CREATED']);
                if ($created !== null) {
                    $note->setCreated($created);
                }
            }

            $hasAuthor = false;
            $author = null;

            if (isset($prop['AUTHOR-NAME']) || isset($prop['AUTHOR'])) {
                $author = new Author();
                $hasAuthor = true;
            }

            if ($hasAuthor && $author) {
                if (isset($prop['AUTHOR-NAME'])) {
                    $author->setName((string) $prop['AUTHOR-NAME']);
                }
                if (isset($prop['AUTHOR'])) {
                    $author->setUri((string) $prop['AUTHOR']);
                }
                $note->setAuthor($author);
            }

            $key = Util::getMapKeyFromPropValue($prop, $noteText, 'n', $i, $map);
            $this->preserveVcardParams($card, 'NOTE', $key, $prop);

            $map[$key] = $note;
        }

        if (!empty($map)) {
            $card->setNoteObjects($map);
        }
    }

    /**
     * This function maps the JSContact "emails" property to the vCard EMAIL property
     *
     * @param ContactCard $card
     */
    public function setEmails(ContactCard $card)
    {
        $emails = $card->getEmails();
        if (!is_array($emails) || empty($emails)) {
            return;
        }

        foreach ($emails as $id => $email) {
            if (!($email instanceof EmailAddress)) {
                continue;
            }

            $addr = $email->getAddress();
            if (!is_string($addr) || trim($addr) === '') {
                continue;
            }

            $params = array();
            if (method_exists($email, 'getPref') && method_exists($email, 'getContexts')) {
                $params = Util::buildContextPrefParams($email);
            } else {
                // Fallback: manually build params
                $types = Util::contextsToVcardTypeParam($email);
                if (!empty($types)) {
                    $params['TYPE'] = $types;
                }
                $pref = Util::prefToVcardParam($email);
                if ($pref !== null) {
                    $params['PREF'] = $pref;
                }
            }

            $label = method_exists($email, 'getLabel') ? $email->getLabel() : null;
            if (is_string($label) && trim($label) !== '') {
                $params['TYPE'] = array_values(array_unique(array_merge($params['TYPE'] ?? [], array($label))));
            }

            $params = Util::addPropIdParam($params, $id);

            $this->vCard->add('EMAIL', $addr, $params);
        }
    }

    /**
     * This function maps the vCard "EMAIL" property to the JSContact "emails" property
     *
     * @param ContactCard $card
     */
    public function getEmails(ContactCard $card)
    {
        $vEmails = $this->vCard->EMAIL;
        if (!AdapterUtil::isSetAndNotNull($vEmails) || empty($vEmails)) {
            return;
        }

        $map = array();
        $i   = 1;

        foreach ($vEmails as $prop) {
            $value = trim((string) $prop);
            if ($value === '') {
                continue;
            }

            $e = new EmailAddress();
            $e->setAddress($value);

            Util::applyCommonContextAndPref($e, $prop);

            if (isset($prop['TYPE'])) {
                $labels = array();
                foreach ((array) $prop['TYPE']->getParts() as $t) {
                    $t = strtolower(trim((string) $t));
                    if ($t !== '' && $t !== 'home' && $t !== 'work' && $t !== 'other') {
                        $labels[] = $t;
                    }
                }
                if (!empty($labels)) {
                    $e->setLabel(implode(', ', $labels));
                }
            }

            $key = Util::getMapKeyFromPropValue($prop, $value, 'e', $i, $map);
            $map[$key] = $e;
        }

        if (!empty($map)) {
            $card->setEmails($map);
        }
    }

    /**
     * This function maps the JSContact "phones" property to the vCard TEL property
     *
     * @param ContactCard $card
     */
    public function setPhones($card)
    {
        $phones = $card->getPhones();
        if (!is_array($phones) || empty($phones)) {
            return;
        }

        foreach ($phones as $phone) {
            if (!($phone instanceof Phone)) {
                continue;
            }

            $number = $phone->getNumber();
            if (!is_string($number) || trim($number) === '') {
                continue;
            }

            $label = strtolower((string)$phone->getLabel());
            $roundcubeTypes = array('home2', 'work2', 'homefax', 'workfax');

            $params = array();
            $pref = Util::prefToVcardParam($phone);
            if ($pref !== null) {
                $params['PREF'] = $pref;
            }

            if (in_array($label, $roundcubeTypes, true)) {
                $params['TYPE'] = array($label);
            } else {
                $types = Util::contextsToVcardTypeParam($phone);
                $features = $phone->getFeatures();
                if (is_array($features)) {
                    foreach ($features as $name => $flag) {
                        if ($flag) {
                            $types[] = ($name === 'mobile') ? 'cell' : $name;
                        }
                    }
                }
                if ($label !== '') {
                    foreach (explode(', ', $label) as $labelPart) {
                        $labelPart = trim($labelPart);
                        if ($labelPart !== '') {
                            $types[] = $labelPart;
                        }
                    }
                }
                if (!empty($types)) {
                    $params['TYPE'] = array_values(array_unique($types));
                }
            }

            $this->vCard->add('TEL', $number, $params);
        }
    }

    /**
     * This function maps the vCard "TEL" property to the JSContact "phones" property
     *
     * @param ContactCard $card
     */
    public function getPhones(ContactCard $card)
    {
        $vPhones = $this->vCard->TEL;
        if (!AdapterUtil::isSetAndNotNull($vPhones) || empty($vPhones)) {
            return;
        }

        $map = array();
        $i   = 1;

        foreach ($vPhones as $prop) {
            $value = trim((string) $prop);
            if ($value === '') {
                continue;
            }

            $p = new Phone();
            $p->setNumber($value);

            $ctx = Util::vCardTypeParamToContexts($prop);
            if (!empty($ctx)) {
                $p->setContexts($ctx);
            }

            $features = array();
            $labels   = array();

            if (isset($prop['TYPE'])) {
                $types = $prop['TYPE']->getParts();
                if (is_array($types)) {
                    foreach ($types as $t) {
                        $t = strtolower(trim((string) $t));
                        if ($t === '' || $t === 'home' || $t === 'work') {
                            continue;
                        }

                        if ($t === 'cell') {
                            $features['mobile'] = true;
                        } elseif (
                            in_array($t, array('voice', 'fax',
                            'pager', 'text', 'textphone', 'video', 'main-number'), true)
                        ) {
                            $features[$t] = true;
                        } else {
                            $labels[] = $t;
                        }
                    }
                }
            }

            if (!empty($features)) {
                $p->setFeatures($features);
            }

            if (!empty($labels)) {
                $p->setLabel(implode(', ', $labels));
            }

            $pref = Util::vCardPrefParamToInt($prop);
            if ($pref !== null) {
                $p->setPref($pref);
            }

            $key = Util::getMapKeyFromPropValue($prop, $value, 'p', $i, $map);
            $map[$key] = $p;
        }

        if (!empty($map)) {
            $card->setPhones($map);
        }
    }

    /**
     * This function maps the JSContact "onlineServices" property to the vCard IMPP, SOCIALPROFILE, and URL properties
     *
     * @param ContactCard $card
     */
    public function setOnlineServices(ContactCard $card)
    {
        $online = $card->getOnlineServices();
        if (!is_array($online) || empty($online)) {
            return;
        }

        foreach ($online as $os) {
            if (!($os instanceof OnlineService)) {
                continue;
            }

            $service = $os->getService();
            $user    = $os->getUser();

            $value = Util::getOnlineServiceExportValue($os);
            if ($value === null || $value === '') {
                continue;
            }

            $params = array();

            if (is_string($service) && $service !== '') {
                $params['SERVICE-TYPE'] = $service;
            }

            if ($user !== null && $user !== '') {
                $params['USERNAME'] = $user;
            }

            $types = Util::contextsToVcardTypeParam($os);
            if (!empty($types)) {
                $params['TYPE'] = $types;
            }

            $pref = Util::prefToVcardParam($os);
            if ($pref !== null) {
                $params['PREF'] = $pref;
            }

            $propName = Util::determineOnlinePropertyType(
                $os->getUri(),
                $os->getService()
            );

            $this->vCard->add($propName, $value, $params);
        }
    }

    /**
     * This function maps the vCard "IMPP", "SOCIALPROFILE" and "URL" properties
     * to the JSContact "onlineServices" property
     *
     * @param ContactCard $card
     */
    public function getOnlineServices(ContactCard $card)
    {
        $map = array();
        $idx = 1;

        $props = array('IMPP', 'SOCIALPROFILE', 'URL');

        foreach ($props as $propName) {
            $items = $propName === 'SOCIALPROFILE'
                ? $this->vCard->__get('SOCIALPROFILE')
                : $this->vCard->{$propName};

            if (!AdapterUtil::isSetAndNotNull($items) || empty($items)) {
                continue;
            }

            foreach ($items as $prop) {
                $value = trim((string) $prop);
                if ($value === '') {
                    continue;
                }

                $os = new OnlineService();

                if (isset($prop['SERVICE-TYPE'])) {
                    $os->setService((string) $prop['SERVICE-TYPE']);
                }

                $serviceType = isset($prop['SERVICE-TYPE'])
                    ? strtolower(trim((string) $prop['SERVICE-TYPE']))
                    : null;

                if (isset($prop['USERNAME'])) {
                    $os->setUser((string) $prop['USERNAME']);
                } else {
                    Util::assignOnlineValue($os, $propName, $value, $serviceType);
                }

                Util::applyCommonContextAndPref($os, $prop);

                $key = Util::getMapKeyFromPropValue($prop, $value, 'os', $idx, $map);
                $map[$key] = $os;
            }
        }

        if (!empty($map)) {
            $card->setOnlineServices($map);
        }
    }

    /**
     * This function maps the vCard "LANG" property to the JSContact "preferredLanguages" property
     *
     * @param ContactCard $card
     */
    public function getPreferredLanguages(ContactCard $card)
    {
        $vLangs = $this->vCard->LANG;
        if (!AdapterUtil::isSetAndNotNull($vLangs) || empty($vLangs)) {
            return;
        }

        $map = array();
        $idx = 1;

        foreach ($vLangs as $prop) {
            $tag = trim((string) $prop);
            if ($tag === '') {
                continue;
            }

            $lp = new LanguagePref();
            $lp->setLanguage($tag);

            Util::applyCommonContextAndPref($lp, $prop);

            $key = Util::getMapKeyFromPropValue($prop, $tag, 'lp', $idx, $map);
            $map[$key] = $lp;
        }

        if (!empty($map)) {
            $card->setPreferredLanguages($map);
        }
    }

    /**
     * This function maps the JSContact "preferredLanguages" property to the vCard LANG property
     *
     * @param ContactCard $card
     */
    public function setPreferredLanguages(ContactCard $card)
    {
        $langs = $card->getPreferredLanguages();
        if (!is_array($langs) || empty($langs)) {
            return;
        }

        foreach ($langs as $id => $lp) {
            if (!($lp instanceof LanguagePref)) {
                continue;
            }

            $tag = trim((string) $lp->getLanguage());
            if ($tag === '') {
                continue;
            }

            $params = array();
            if (method_exists($lp, 'getPref') && method_exists($lp, 'getContexts')) {
                $params = Util::buildContextPrefParams($lp);
            } else {
                // Fallback: manually build params
                $ctx = $lp->getContexts();
                if (is_array($ctx)) {
                    $types = array();
                    if (!empty($ctx['private'])) {
                        $types[] = 'home';
                    }
                    if (!empty($ctx['work'])) {
                        $types[] = 'work';
                    }
                    if (!empty($types)) {
                        $params['TYPE'] = $types;
                    }
                }
                $pref = $lp->getPref();
                if (is_int($pref) && $pref > 0) {
                    $params['PREF'] = (string) $pref;
                }
            }
            $params = Util::addPropIdParam($params, $id);

            $this->vCard->add('LANG', $tag, $params);
        }
    }

    /**
     * Creates a JSContact Media object from a URI, kind, and optional vCard property for extra parameters.
     *
     * @param string     $uri
     * @param string     $kind  One of: photo, logo, sound.
     * @param mixed|null $prop
     * @return object|null
     */
    protected function makeMediaObject($uri, $kind, $prop = null)
    {
        return Util::createMediaObject($uri, $kind, $prop);
    }

    /**
     * This function maps the vCard "PHOTO", "LOGO" and "SOUND" properties to the JSContact "media" property
     *
     * @param ContactCard $card
     */
    public function getMedia(ContactCard $card)
    {
        $map = array();
        $idx = 1;

        $sources = array(
            'PHOTO' => 'photo',
            'LOGO'  => 'logo',
            'SOUND' => 'sound',
        );

        foreach ($sources as $propName => $kind) {
            $items = $this->vCard->{$propName};
            if (!AdapterUtil::isSetAndNotNull($items) || empty($items)) {
                continue;
            }

            foreach ($items as $prop) {
                if ($prop instanceof Property\Binary) {
                    // Legacy vCard 3.0-style inline binary (e.g. PHOTO;ENCODING=b:...). Sabre decodes this to
                    // raw bytes internally, so (string) $prop would yield raw binary instead of a data: URI.
                    $mediaType = $this->guessBinaryMediaType($prop);
                    $uri = 'data:' . $mediaType . ';base64,' . base64_encode($prop->getValue());
                } else {
                    $uri = trim((string) $prop);
                }

                if ($uri === '') {
                    continue;
                }

                // vCard 3.0 ENCODING=b: Sabre VObject decodes the base64 to raw binary bytes.
                // Re-encode as a data URI so the value is valid UTF-8 and JSON-safe.
                if (isset($prop['ENCODING']) && strtolower((string) $prop['ENCODING']) === 'b') {
                    $typeParam = isset($prop['TYPE']) ? strtolower((string) $prop['TYPE']) : 'jpeg';
                    $mimeType = strpos($typeParam, '/') !== false ? $typeParam : 'image/' . $typeParam;
                    $uri = 'data:' . $mimeType . ';base64,' . base64_encode($uri);
                }

                $media = $this->makeMediaObject($uri, $kind, $prop);
                if ($media !== null) {
                    $key = Util::getMapKeyFromPropValue($prop, $uri, 'm', $idx, $map);
                    $map[$key] = $media;
                }
            }
        }

        if (!empty($map)) {
            $card->setMedia($map);
        }
    }

    /**
     * Determines the MIME media type for a legacy inline binary vCard property (e.g. PHOTO;ENCODING=b),
     * using the MEDIATYPE parameter if present, falling back to the legacy TYPE parameter
     * (e.g. TYPE=PNG, TYPE=JPEG), and finally a generic binary type if neither is set or recognized.
     *
     * @param Property\Binary $prop
     * @return string
     */
    protected function guessBinaryMediaType($prop)
    {
        if (isset($prop['MEDIATYPE'])) {
            $mediaType = trim((string) $prop['MEDIATYPE']);
            if ($mediaType !== '') {
                return $mediaType;
            }
        }

        $legacyImageTypes = array(
            'JPEG' => 'image/jpeg',
            'JPG'  => 'image/jpeg',
            'PNG'  => 'image/png',
            'GIF'  => 'image/gif',
            'BMP'  => 'image/bmp',
            'TIFF' => 'image/tiff',
            'TIF'  => 'image/tiff',
        );

        if (isset($prop['TYPE'])) {
            foreach ($prop['TYPE']->getParts() as $type) {
                $type = strtoupper(trim($type));
                if (isset($legacyImageTypes[$type])) {
                    return $legacyImageTypes[$type];
                }
            }
        }

        return 'application/octet-stream';
    }

    /**
     * This function maps the JSContact "media" property to the vCard PHOTO, LOGO, or SOUND properties
     *
     * @param ContactCard $card
     */
    public function setMedia(ContactCard $card)
    {
        $mediaMap = $card->getMedia();
        if (!is_array($mediaMap) || empty($mediaMap)) {
            return;
        }

        $kindToVcard = array(
            'photo' => 'PHOTO',
            'logo'  => 'LOGO',
            'sound' => 'SOUND',
        );

        foreach ($mediaMap as $id => $media) {
            if (!is_object($media)) {
                continue;
            }

            $kind = strtolower((string) $media->getKind());

            if ($kind === null || !isset($kindToVcard[$kind])) {
                continue;
            }

            $uri = $media->getUri();

            if (!is_string($uri) || trim($uri) === '') {
                continue;
            }

            $params = $this->buildCommonUriObjectParams($media, $id);

            $this->vCard->add($kindToVcard[$kind], $uri, $params);
        }
    }

    /**
     * This function maps the vCard "SOURCE" and "ORG-DIRECTORY" properties to the JSContact "directories" property
     *
     * @param ContactCard $card
     */
    public function getDirectories(ContactCard $card)
    {
        $map = array();
        $idx = 1;

        $sources = array(
            'SOURCE'        => 'entry',
            'ORG-DIRECTORY' => 'directory',
        );

        foreach ($sources as $propName => $kind) {
            $items = $propName === 'ORG-DIRECTORY'
                ? $this->vCard->__get('ORG-DIRECTORY')
                : $this->vCard->{$propName};

            if (!AdapterUtil::isSetAndNotNull($items) || empty($items)) {
                continue;
            }

            foreach ($items as $prop) {
                $uri = trim((string) $prop);
                if ($uri === '') {
                    continue;
                }

                $directory = new Directory($kind, $uri);

                if (isset($prop['INDEX']) && method_exists($directory, 'setListAs')) {
                    $rawIndex = trim((string) $prop['INDEX']);
                    if ($rawIndex !== '' && ctype_digit($rawIndex)) {
                        $directory->setListAs((int) $rawIndex);
                    }
                }

                if (isset($prop['MEDIATYPE'])) {
                    $directory->setMediaType((string) $prop['MEDIATYPE']);
                }

                Util::applyCommonContextAndPref($directory, $prop);

                $key = Util::getMapKeyFromPropValue($prop, $uri, 'd', $idx, $map);
                $map[$key] = $directory;
            }
        }

        if (!empty($map)) {
            $card->setDirectories($map);
        }
    }

    /**
     * This function maps the JSContact "directories" property to the vCard SOURCE or ORG-DIRECTORY properties
     *
     * @param ContactCard $card
     */
    public function setDirectories(ContactCard $card)
    {
        $directories = $card->getDirectories();
        if (!is_array($directories) || empty($directories)) {
            return;
        }

        foreach ($directories as $id => $dir) {
            if (!is_object($dir)) {
                continue;
            }

            $kind = strtolower((string) $dir->getKind());
            $uri = $dir->getUri();

            if ($uri === null || $uri === '') {
                continue;
            }

            $propName = null;
            if ($kind === 'entry') {
                $propName = 'SOURCE';
            } elseif ($kind === 'directory') {
                $propName = 'ORG-DIRECTORY';
            }

            if ($propName === null) {
                continue;
            }

            $params = $this->buildCommonUriObjectParams($dir, $id);

            // Add INDEX parameter if present
            if (method_exists($dir, 'getListAs')) {
                $listAs = $dir->getListAs();
                if (is_int($listAs)) {
                    $params['INDEX'] = (string) $listAs;
                }
            }

            $this->vCard->add($propName, $uri, $params);
        }
    }

    /**
     * This function maps the vCard "URL", "CONTACT-URI" and "ATTACH" properties to the JSContact "links" property
     *
     * @param ContactCard $card
     */
    public function getLinks(ContactCard $card)
    {
        $map = array();
        $idx = 1;

        $sources = array(
            'URL'         => null,
            'CONTACT-URI' => 'contact',
            // "attachment" is not a registered Link kind (RFC 9555 only defines "contact"),
            // so this uses the vendor-specific form the spec allows for custom values.
            'ATTACH'      => 'audriga.com:attachment',
        );

        foreach ($sources as $propName => $kind) {
            $items = ($propName === 'CONTACT-URI' || $propName === 'ATTACH')
                ? $this->vCard->__get($propName)
                : $this->vCard->{$propName};

            if (!AdapterUtil::isSetAndNotNull($items) || empty($items)) {
                continue;
            }

            foreach ($items as $prop) {
                $uri = trim((string) $prop);
                if ($uri === '') {
                    continue;
                }

                 $link = new Link($uri);

                if (!$link) {
                    continue;
                }

                $link->setUri($uri);

                if ($kind !== null) {
                    $link->setKind($kind);
                }

                if (isset($prop['MEDIATYPE'])) {
                    $link->setMediaType((string) $prop['MEDIATYPE']);
                }

                Util::applyCommonContextAndPref($link, $prop);

                $key = Util::getMapKeyFromPropValue($prop, $uri, 'l', $idx, $map);
                $map[$key] = $link;
            }
        }

        if (!empty($map)) {
            $card->setLinks($map);
        }
    }

    /**
     * This function maps the JSContact "links" property to the vCard URL, CONTACT-URI or ATTACH properties
     *
     * @param ContactCard $card
     */
    public function setLinks(ContactCard $card)
    {
        $links = $card->getLinks();
        if (!is_array($links) || empty($links)) {
            return;
        }

        foreach ($links as $id => $link) {
            if (!is_object($link)) {
                continue;
            }

            $uri = $link->getUri();
            if ($uri === null || $uri === '') {
                continue;
            }

            $kind = strtolower((string) $link->getKind());

            if ($kind === 'audriga.com:attachment') {
                $propName = 'ATTACH';
            } elseif ($kind === 'contact') {
                $propName = 'CONTACT-URI';
            } else {
                $propName = 'URL';
            }

            $params = $this->buildCommonUriObjectParams($link, $id);

            $this->vCard->add($propName, $uri, $params);
        }
    }

    /**
     * This function maps the vCard "KEY" property to the JSContact "cryptoKeys" property
     *
     * @param ContactCard $card
     */
    public function getCryptoKeys(ContactCard $card)
    {
        $items = $this->vCard->KEY;
        if (!AdapterUtil::isSetAndNotNull($items) || empty($items)) {
            return;
        }

        $map = array();
        $idx = 1;

        foreach ($items as $prop) {
            $uri = trim((string) $prop);
            if ($uri === '') {
                continue;
            }

            $key = new CryptoKey($uri);

            if (isset($prop['MEDIATYPE'])) {
                $key->setMediaType((string) $prop['MEDIATYPE']);
            }

            Util::applyCommonContextAndPref($key, $prop);

            $mapKey = Util::getMapKeyFromPropValue($prop, $uri, 'k', $idx, $map);
            $map[$mapKey] = $key;
        }

        if (!empty($map)) {
            $card->setCryptoKeys($map);
        }
    }

    /**
     * This function maps the JSContact "cryptoKeys" property to the vCard KEY property
     *
     * @param ContactCard $card
     */
    public function setCryptoKeys(ContactCard $card)
    {
        $keys = $card->getCryptoKeys();
        if (!is_array($keys) || empty($keys)) {
            return;
        }

        foreach ($keys as $id => $key) {
            if (!is_object($key)) {
                continue;
            }

            $uri = $key->getUri();
            if ($uri === null || $uri === '') {
                continue;
            }

            $params = $this->buildCommonUriObjectParams($key, $id);

            $this->vCard->add('KEY', $uri, $params);
        }
    }

    /**
     * This function maps the vCard "CALADRURI" property to the JSContact "schedulingAddresses" property
     *
     * @param ContactCard $card
     */
    public function getSchedulingAddresses(ContactCard $card)
    {
        $items = $this->vCard->__get('CALADRURI');
        if (!AdapterUtil::isSetAndNotNull($items) || empty($items)) {
            return;
        }

        $map = array();
        $idx = 1;

        foreach ($items as $prop) {
            $uri = trim((string) $prop);
            if ($uri === '') {
                continue;
            }

            $sched = new SchedulingAddress();

            if (!$sched) {
                continue;
            }

            $sched->setUri($uri);

            Util::applyCommonContextAndPref($sched, $prop);

            $key = Util::getMapKeyFromPropValue($prop, $uri, 'sa', $idx, $map);
            $map[$key] = $sched;
        }

        if (!empty($map)) {
            $card->setSchedulingAddresses($map);
        }
    }

    /**
     * This function maps the JSContact "schedulingAddresses" property to the vCard CALADRURI property
     *
     * @param ContactCard $card
     */
    public function setSchedulingAddresses(ContactCard $card)
    {
        $schedules = $card->getSchedulingAddresses();
        if (!is_array($schedules) || empty($schedules)) {
            return;
        }

        foreach ($schedules as $id => $sched) {
            if (!is_object($sched)) {
                continue;
            }

            $uri = $sched->getUri();
            if ($uri === null || $uri === '') {
                continue;
            }

            $params = array();

            $types = Util::contextsToVcardTypeParam($sched);
            if (!empty($types)) {
                $params['TYPE'] = $types;
            }

            $pref = Util::prefToVcardParam($sched);
            if ($pref !== null) {
                $params['PREF'] = $pref;
            }

            $params = Util::addPropIdParam($params, $id);

            $this->vCard->add('CALADRURI', $uri, $params);
        }
    }

    /**
     * This function maps the vCard "CALURI" and "FBURL" properties to the JSContact "calendars" property
     *
     * @param ContactCard $card
     */
    public function getCalendars(ContactCard $card)
    {
        $map = array();
        $idx = 1;

        // Each entry is [vCard property name, JSContact kind].
        $sources = array(
            array('CALURI', 'calendar'),
            array('FBURL',  'freeBusy'),
        );

        foreach ($sources as list($propName, $kind)) {
            $items = $this->vCard->__get($propName);
            if (!AdapterUtil::isSetAndNotNull($items) || empty($items)) {
                continue;
            }

            foreach ($items as $prop) {
                $uri = trim((string) $prop);
                if ($uri === '') {
                    continue;
                }

                $calendar = new Calendar();

                if (!$calendar) {
                    continue;
                }

                $calendar->setKind($kind);
                $calendar->setUri($uri);

                if (isset($prop['MEDIATYPE'])) {
                    $calendar->setMediaType((string) $prop['MEDIATYPE']);
                }

                Util::applyCommonContextAndPref($calendar, $prop);

                $key = Util::getMapKeyFromPropValue($prop, $uri, 'cal', $idx, $map);
                $map[$key] = $calendar;
            }
        }

        if (!empty($map)) {
            $card->setCalendars($map);
        }
    }

    /**
     * This function maps the JSContact "calendars" property to the vCard CALURI or FBURL properties
     *
     * @param ContactCard $card
     */
    public function setCalendars(ContactCard $card)
    {
        $calendars = $card->getCalendars();
        if (!is_array($calendars) || empty($calendars)) {
            return;
        }

        foreach ($calendars as $id => $calendar) {
            if (!is_object($calendar)) {
                continue;
            }

            $uri = $calendar->getUri();
            if ($uri === null || $uri === '') {
                continue;
            }

            $kind = strtolower(trim((string) $calendar->getKind()));
            if ($kind === 'freebusy') {
                $propName = 'FBURL';
            } elseif ($kind === 'calendar') {
                $propName = 'CALURI';
            } else {
                continue;
            }

            $params = array();

            $mt = $calendar->getMediaType();
            if (is_string($mt) && $mt !== '') {
                $params['MEDIATYPE'] = $mt;
            }

            $types = Util::contextsToVcardTypeParam($calendar);
            if (!empty($types)) {
                $params['TYPE'] = $types;
            }

            $pref = Util::prefToVcardParam($calendar);
            if ($pref !== null) {
                $params['PREF'] = $pref;
            }

            $params = Util::addPropIdParam($params, $id);

            $this->vCard->add($propName, $uri, $params);
        }
    }

    /**
     * Writes ADR property with JSCOMPS parameter reconstructed from ordered components.
     *
     * @param Address $address
     * @param array $components
     * @param string $id
     */
    protected function setAddressWithJscomps($address, $components, $id)
    {
        $kindToPosition = Util::getAddressKindToPositionMap();
        $defaultSep = '';

        if (method_exists($address, 'getDefaultSeparator')) {
            $sep = $address->getDefaultSeparator();
            if ($sep !== null && $sep !== '') {
                $defaultSep = $sep;
            }
        }

        list($parts, $jscompsValue) = Util::buildJscompsData(
            $components,
            $kindToPosition,
            $defaultSep,
            17
        );

        $params = array('JSCOMPS' => $jscompsValue);

        $fullAddr = $address->getFullAddress();
        if ($fullAddr) {
            $params['LABEL'] = $fullAddr;
        }

        $countryCode = $address->getCountryCode();
        if ($countryCode) {
            $params['CC'] = $countryCode;
        }

        $coordinates = $address->getCoordinates();
        if ($coordinates) {
            $params['GEO'] = $coordinates;
        }

        $timeZone = $address->getTimeZone();
        if ($timeZone) {
            $params['TZ'] = $timeZone;
        }

        $types = Util::contextsToVcardTypeParam($address);
        if (!empty($types)) {
            $params['TYPE'] = $types;
        }

        $pref = Util::prefToVcardParam($address);
        if ($pref !== null) {
            $params['PREF'] = $pref;
        }

        $params = Util::addPropIdParam($params, $id);

        $this->vCard->add('ADR', $parts, $params);
    }

    /**
     * This function maps the JSContact "addresses" property to the vCard ADR property
     *
     * @param ContactCard $card
     */
    public function setAddresses(ContactCard $card)
    {
        $addresses = $card->getAddresses();
        if (!is_array($addresses)) {
            return;
        }

        foreach ($addresses as $id => $address) {
            if (!($address instanceof Address)) {
                continue;
            }

            $timeZone      = $address->getTimeZone();
            $components    = $address->getComponents();
            $fullAddr      = $address->getFullAddress();
            $coordinates   = $address->getCoordinates();
            $countryCode   = $address->getCountryCode();
            $hasComponents = is_array($components) && !empty($components);

            // Standalone timezone property
            if ($timeZone && !$hasComponents && !$fullAddr && !$coordinates && !$countryCode) {
                $this->addSingleProperty('TZ', $timeZone);
                continue;
            }

            $isOrdered = method_exists($address, 'getIsOrdered') ? $address->getIsOrdered() : false;

            if ($isOrdered && $hasComponents) {
                $this->setAddressWithJscomps($address, $components, $id);
                continue;
            }

            // Initialize 17 ADR parts (RFC 9554 extended format)
            $parts = array_fill(0, 17, '');

            // Component kind to index
            $kindToIndex = Util::getAddressKindToPositionMap();

            if ($hasComponents) {
                foreach ($components as $comp) {
                    if (!is_object($comp)) {
                        continue;
                    }

                    $kind = $comp->getKind();
                    $value = $comp->getValue();

                    if (isset($kindToIndex[$kind]) && is_string($value) && $value !== '') {
                        $parts[$kindToIndex[$kind]] = $value;
                    }
                }
            }

            // if no components mapped and we have fullAddr, use it as street
            $hasAny = (bool) array_filter($parts);
            if (!$hasAny && $fullAddr) {
                $parts[2] = $fullAddr;
            }

            $params = array();

            if ($countryCode) {
                $params['CC'] = $countryCode;
            }
            if ($coordinates) {
                $params['GEO'] = $coordinates;
            }
            if ($timeZone) {
                $params['TZ'] = $timeZone;
            }
            if ($fullAddr) {
                $params['LABEL'] = $fullAddr;
            }

            $types = Util::contextsToVcardTypeParam($address);
            if (!empty($types)) {
                $params['TYPE'] = $types;
            }

            $pref = Util::prefToVcardParam($address);
            if ($pref !== null) {
                $params['PREF'] = $pref;
            }

            $params = Util::addPropIdParam($params, $id);

            $this->vCard->add('ADR', $parts, $params);
        }
    }

    /**
     * This function maps the vCard "ADR" property to the JSContact "addresses" property
     *
     * @param ContactCard $card
     */
    public function getAddresses(ContactCard $card)
    {
        $vAddrs = $this->vCard->ADR;
        if (!AdapterUtil::isSetAndNotNull($vAddrs) || empty($vAddrs)) {
            $vAddrs = [];
        }

        $map = array();
        $i = 1;

        foreach ($vAddrs as $vAddr) {
            if (!($vAddr instanceof Property)) {
                continue;
            }

            $parts = $vAddr->getParts();
            if (!AdapterUtil::isSetAndNotNull($parts) || empty($parts)) {
                continue;
            }

            $a = new Address();

            if (isset($vAddr['LABEL'])) {
                $a->setFullAddress((string) $vAddr['LABEL']);
            }

            $hasJscomps = isset($vAddr['JSCOMPS']);

            if ($hasJscomps) {
                $jscompsValue = (string) $vAddr['JSCOMPS'];
                $positionToKind = Util::getAddressPositionToKindMap();

                $components = Util::parseJscompsData(
                    $jscompsValue,
                    $parts,
                    $positionToKind,
                    new AddressComponent()
                );

                if (!empty($components)) {
                    $a->setComponents($components);
                    $a->setIsOrdered(true);

                    $defaultSep = Util::getDefaultSeparatorFromJscomps($jscompsValue);
                    if ($defaultSep !== null) {
                        $a->setDefaultSeparator($defaultSep);
                    }
                }
            } else {
                $isExtended = count($parts) > 7;
                $positionToKind = $isExtended
                    ? Util::getAddressPositionToKindMap()
                    : Util::getBasicAddressPositionToKindMap();

                $components = Util::buildComponentsFromParts(
                    $parts,
                    $positionToKind,
                    new AddressComponent()
                );

                if (!empty($components)) {
                    $a->setComponents($components);
                    $a->setIsOrdered(true);
                    $a->setDefaultSeparator(', ');
                }
            }

            // Generate fullAddress if not set
            if ($a->getFullAddress() === null) {
                $comps = $a->getComponents();
                if (!empty($comps)) {
                    $fullParts = array();
                    foreach ($comps as $comp) {
                        $val = $comp->getValue();
                        if ($val !== null && $val !== '') {
                            $fullParts[] = $val;
                        }
                    }
                    if (!empty($fullParts)) {
                        $a->setFullAddress(implode(', ', $fullParts));
                    }
                }
            }

            if (isset($vAddr['CC'])) {
                $a->setCountryCode((string) $vAddr['CC']);
            }
            if (isset($vAddr['GEO'])) {
                $a->setCoordinates((string) $vAddr['GEO']);
            }
            if (isset($vAddr['TZ'])) {
                $a->setTimeZone((string) $vAddr['TZ']);
            }

            $ctx = Util::vCardTypeParamToContexts($vAddr);
            if (!empty($ctx)) {
                $a->setContexts($ctx);
            }

            $pref = Util::vCardPrefParamToInt($vAddr);
            if ($pref !== null) {
                $a->setPref($pref);
            }

            $key = Util::getMapKeyFromPropValue($vAddr, json_encode($parts), 'a', $i, $map);
            $map[$key] = $a;
        }

        $standaloneTz = $this->vCard->__get('TZ');
        if (AdapterUtil::isSetAndNotNull($standaloneTz)) {
            $tzValue = trim((string) $standaloneTz);
            if ($tzValue !== '') {
                $a = new Address();
                $a->setTimeZone($tzValue);
                $map['a' . $i++] = $a;
            }
        }

        // A standalone GEO property (not attached to an ADR) has no dedicated JSContact field,
        // so it is stored on a synthetic Address the same way a standalone TZ is above.
        $standaloneGeo = $this->vCard->__get('GEO');
        if (AdapterUtil::isSetAndNotNull($standaloneGeo)) {
            $geoValue = trim((string) $standaloneGeo);
            if ($geoValue !== '') {
                $a = new Address();
                $a->setCoordinates($geoValue);
                $map['a' . $i++] = $a;
            }
        }

        if (!empty($map)) {
            $card->setAddresses($map);
        }
    }

    /**
     * Returns the BDAY date as Y-m-d, or '0000-00-00' if it's missing or can't be parsed.
     * Handles both plain dates and date-time values like 19950505T000000Z.
     */
    protected function getBirthday()
    {
        $bday = $this->vCard->BDAY;
        if (!AdapterUtil::isSetAndNotNull($bday)) {
            return '0000-00-00';
        }

        $raw = trim((string) $bday);
        if ($raw === '') {
            return '0000-00-00';
        }

        $utc = Util::parseDateTimeToJscontactUtc($raw);
        if ($utc !== null) {
            return substr($utc, 0, 10);
        }

        $jmap = AdapterUtil::parseDateTime($raw, 'Y-m-d', 'Y-m-d', 'Ymd');
        return $jmap === null ? '0000-00-00' : $jmap;
    }

    /**
     * Converts a JSContact PartialDate or Timestamp object (RFC 9553) to a "Y-m-d" string.
     * Returns the value unchanged if it's neither shape.
     *
     * @param mixed $value
     * @return mixed
     */
    protected function partialDateOrTimestampToYmd($value)
    {
        if (!is_array($value) && !is_object($value)) {
            return $value;
        }

        $value = (array) $value;

        if (isset($value['year']) && isset($value['month']) && isset($value['day'])) {
            return sprintf('%04d-%02d-%02d', $value['year'], $value['month'], $value['day']);
        }

        if (isset($value['utc'])) {
            return substr((string) $value['utc'], 0, 10);
        }

        return $value;
    }

    /**
     * Writes a Y-m-d birthday to the vCard BDAY property.
     */
    protected function setBirthday($birthday)
    {
        $birthday = $this->partialDateOrTimestampToYmd($birthday);

        $vDate = Util::parseDateToVcardDate($birthday);
        if ($vDate !== null) {
            $this->addSingleProperty('BDAY', $vDate, array('VALUE' => 'date'));
        }
    }

    /**
     * Returns the ANNIVERSARY date as Y-m-d, or '0000-00-00' if it's missing or can't be parsed.
     * Handles both plain dates and date-time values like 20051010T000000Z.
     */
    protected function getAnniversary()
    {
        $ann = $this->vCard->__get('ANNIVERSARY');
        if (!AdapterUtil::isSetAndNotNull($ann)) {
            return '0000-00-00';
        }

        $raw = trim((string) $ann);
        if ($raw === '') {
            return '0000-00-00';
        }

        $utc = Util::parseDateTimeToJscontactUtc($raw);
        if ($utc !== null) {
            return substr($utc, 0, 10);
        }

        $jmap = AdapterUtil::parseDateTime($raw, 'Ymd', 'Y-m-d', 'Y-m-d');
        return $jmap === null ? '0000-00-00' : $jmap;
    }

    /**
     * Writes a Y-m-d anniversary to the vCard ANNIVERSARY property.
     */
    protected function setAnniversary($anniversary)
    {
        $anniversary = $this->partialDateOrTimestampToYmd($anniversary);

        $vDate = Util::parseDateToVcardDate($anniversary);
        if ($vDate !== null) {
            $this->addSingleProperty('ANNIVERSARY', $vDate, array('VALUE' => 'date'));
        }
    }

    /**
     * Returns the raw BIRTHPLACE value, or null if it's not set.
     * Unescapes any literal \n sequences in the value.
     */
    protected function getBirthPlaceRaw()
    {
        $p = $this->vCard->__get('BIRTHPLACE');
        if (!AdapterUtil::isSetAndNotNull($p)) {
            return null;
        }
        $raw = str_replace("\\n", "\n", (string) $p);
        $raw = trim($raw);
        return $raw === '' ? null : $raw;
    }

    /**
     * Returns the DEATHDATE as Y-m-d, or '0000-00-00' if it's missing or can't be parsed.
     */
    protected function getDeathDate()
    {
        $p = $this->vCard->__get('DEATHDATE');
        if (!AdapterUtil::isSetAndNotNull($p)) {
            return '0000-00-00';
        }

        $raw = trim((string) $p);
        if ($raw === '') {
            return '0000-00-00';
        }

        $utc = Util::parseDateTimeToJscontactUtc($raw);
        if ($utc !== null) {
            return substr($utc, 0, 10);
        }

        $jmap = AdapterUtil::parseDateTime($raw, 'Y-m-d', 'Y-m-d', 'Ymd');
        return $jmap === null ? '0000-00-00' : $jmap;
    }

    /**
     * Writes a Y-m-d death date to the vCard DEATHDATE property.
     */
    protected function setDeathDate($deathDate)
    {
        $deathDate = $this->partialDateOrTimestampToYmd($deathDate);

        $vDate = Util::parseDateToVcardDate($deathDate);
        if ($vDate !== null) {
            $this->addSingleProperty('DEATHDATE', $vDate, array('VALUE' => 'date'));
        }
    }

    /**
     * Returns the raw DEATHPLACE value, or null if it's not set.
     *
     * @return string|null
     */
    protected function getDeathPlaceRaw()
    {
        $p = $this->vCard->__get('DEATHPLACE');
        if (!AdapterUtil::isSetAndNotNull($p)) {
            return null;
        }
        $raw = str_replace("\\n", "\n", (string) $p);
        $raw = trim($raw);
        return $raw === '' ? null : $raw;
    }

    /**
     * Converts a raw place string (plain text or geo: URI) to a JSContact Address object.
     *
     * @param string $raw
     * @return Address|null
     */
    protected function placeRawToAddress($raw)
    {
        return Util::placeToAddress($raw, $this->placeTextAsFullAddress);
    }

    /**
     * Pulls the place value (coordinates or text) out of a JSContact Address so it can be
     * written to a BIRTHPLACE or DEATHPLACE vCard property.
     *
     * @param Address $addr
     * @return string|null
     */
    protected function getPlaceValueFromAddress(Address $addr)
    {
        return Util::addressToPlace($addr, $this->placeTextAsFullAddress);
    }

    /**
     * Writes a JSContact Address to the vCard BIRTHPLACE property.
     *
     * @param Address $addr
     */
    protected function setBirthPlaceFromAddress(Address $addr)
    {
        $value = $this->getPlaceValueFromAddress($addr);
        if ($value !== null) {
            $this->addSingleProperty('BIRTHPLACE', $value);
        }
    }

    /**
     * Writes a JSContact Address to the vCard DEATHPLACE property.
     *
     * @param Address $addr
     */
    protected function setDeathPlaceFromAddress(Address $addr)
    {
        $value = $this->getPlaceValueFromAddress($addr);
        if ($value !== null) {
            $this->addSingleProperty('DEATHPLACE', $value);
        }
    }

    /**
     * This function maps the JSContact "anniversaries" property to the vCard BDAY, BIRTHPLACE,
     * DEATHDATE, DEATHPLACE, and ANNIVERSARY properties
     *
     * @param ContactCard $card
     */
    public function setAnniversaries(ContactCard $card)
    {
        $anns = $card->getAnniversaries();
        if (!is_array($anns) || empty($anns)) {
            return;
        }

        $birth   = null;
        $death   = null;
        $wedding = null;

        foreach ($anns as $ann) {
            if (!($ann instanceof Anniversary)) {
                continue;
            }

            $kind  = strtolower(trim((string) $ann->getKind()));
            $label = strtolower(trim((string) $ann->getLabel()));

            if ($kind === 'birth' && $birth === null) {
                $birth = $ann;
            } elseif ($kind === 'death' && $death === null) {
                $death = $ann;
            } elseif (
                $wedding === null
                && (
                    $kind === 'wedding'
                    || ($kind === 'other' && in_array($label, array('wedding',
                    'marriage', 'marriage date', 'anniversary'), true))
                )
            ) {
                $wedding = $ann;
            }
        }

        if ($birth instanceof Anniversary) {
            $this->setBirthday($birth->getDate());
            $place = $birth->getPlace();
            if ($place instanceof Address) {
                $this->setBirthPlaceFromAddress($place);
            }
        }

        if ($death instanceof Anniversary) {
            $this->setDeathDate($death->getDate());
            $place = $death->getPlace();
            if ($place instanceof Address) {
                $this->setDeathPlaceFromAddress($place);
            }
        }

        if ($this->mapVcardAnniversaryToWedding && $wedding instanceof Anniversary) {
            $this->setAnniversary($wedding->getDate());
        }
    }

    /**
     * Converts a "Y-m-d" date string to a JSContact PartialDate object.
     * Returns null if the date is missing or unset ('0000-00-00').
     *
     * @param string|null $ymd
     * @return object|null
     */
    private function toPartialDate($ymd)
    {
        if ($ymd === null || $ymd === '0000-00-00') {
            return null;
        }

        $parts = explode('-', $ymd);
        if (count($parts) !== 3) {
            return null;
        }

        [$y, $m, $d] = array_map('intval', $parts);

        return (object) array_filter([
            '@type' => 'PartialDate',
            'year'  => $y ?: null,
            'month' => $m ?: null,
            'day'   => $d ?: null,
        ], function ($val) {
            return $val !== null;
        });
    }

    /**
     * This function maps the vCard "BDAY", "BIRTHPLACE", "DEATHDATE", "DEATHPLACE" and "ANNIVERSARY" properties
     * to the JSContact "anniversaries" property
     *
     * @param ContactCard $card
     */
    public function getAnniversaries(ContactCard $card)
    {
        $anns = array();

        $bday   = $this->getBirthday();
        $bplace = $this->getBirthPlaceRaw();
        if ($bday !== '0000-00-00' || $bplace !== null) {
            $a = new Anniversary();
            $a->setKind('birth');
            if ($bday !== '0000-00-00') {
                $a->setDate($this->toPartialDate($bday));
            }
            if ($bplace !== null) {
                $addr = $this->placeRawToAddress($bplace);
                if ($addr instanceof Address) {
                    $a->setPlace($addr);
                }
            }
            $anns["ann" . (count($anns) + 1)] = $a;
        }

        $ddate  = $this->getDeathDate();
        $dplace = $this->getDeathPlaceRaw();
        if ($ddate !== '0000-00-00' || $dplace !== null) {
            $a = new Anniversary();
            $a->setKind('death');
            if ($ddate !== '0000-00-00') {
                $a->setDate($this->toPartialDate($ddate));
            }
            if ($dplace !== null) {
                $addr = $this->placeRawToAddress($dplace);
                if ($addr instanceof Address) {
                    $a->setPlace($addr);
                }
            }
            $anns["ann" . (count($anns) + 1)] = $a;
        }

        if ($this->mapVcardAnniversaryToWedding) {
            $anniv = $this->getAnniversary();
            if ($anniv !== '0000-00-00') {
                $a = new Anniversary();
                $a->setKind('wedding');
                $a->setLabel('anniversary');
                $a->setDate($this->toPartialDate($anniv));
                $anns["ann" . (count($anns) + 1)] = $a;
            }
        }

        if (!empty($anns)) {
            $card->setAnniversaries($anns);
        }
    }

    /**
     * This function maps the JSContact "relatedTo" property to the vCard RELATED property
     *
     * @param ContactCard $card
     */
    public function setRelatedTo(ContactCard $card)
    {
        $relatedTo = $card->getRelatedTo();
        if (!is_array($relatedTo) || empty($relatedTo)) {
            return;
        }

        foreach ($relatedTo as $key => $relationObj) {
            if ($key === null || $key === '') {
                continue;
            }

            if (!is_object($relationObj)) {
                $this->vCard->add('RELATED', $key);
                continue;
            }

            $relationMap = $relationObj->getRelation();
            $types       = array();

            if (is_array($relationMap)) {
                foreach ($relationMap as $type => $flag) {
                    if ($flag) {
                        $types[] = $type;
                    }
                }
            }

            if (empty($types)) {
                $this->vCard->add('RELATED', $key);
            } else {
                $this->vCard->add('RELATED', $key, array('TYPE' => $types));
            }
        }
    }

    /**
     * This function maps the vCard "RELATED" property to the JSContact "relatedTo" property
     *
     * @param ContactCard $card
     */
    public function getRelatedTo(ContactCard $card)
    {
        $vRelated = $this->vCard->RELATED;
        if (!AdapterUtil::isSetAndNotNull($vRelated) || empty($vRelated)) {
            return;
        }

        $relatedMap = array();

        foreach ($vRelated as $rel) {
            $key = trim((string) $rel);
            if ($key === '') {
                continue;
            }

            $relationTypes = array();
            if (isset($rel['TYPE'])) {
                $typeParts = $rel['TYPE']->getParts();
                if (is_array($typeParts)) {
                    foreach ($typeParts as $type) {
                        if ($type !== '' && $type !== null) {
                            $relationTypes[$type] = true;
                        }
                    }
                }
            }

            // PHP serializes an empty array as a JSON array ([]), but JSContact expects the
            // "relation" property to always be a map/object, even when there's no known type.
            $relationObj = new Relation();
            $relationObj->setRelation(empty($relationTypes) ? (object) [] : $relationTypes);
            $relatedMap[$key] = $relationObj;
        }

        if (!empty($relatedMap)) {
            $card->setRelatedTo($relatedMap);
        }
    }

    /**
     * This function maps the JSContact "members" property to the vCard MEMBER property and sets KIND to "group"
     *
     * @param ContactCard $card
     */
    public function setMembers(ContactCard $card)
    {
        $members = $card->getMembers();
        if (!is_array($members) || empty($members)) {
            return;
        }

        $wroteMember = false;
        foreach ($members as $uid => $flag) {
            if ($uid === null || $uid === '' || $flag !== true) {
                continue;
            }

            $this->vCard->add('MEMBER', $uid, array('VALUE' => 'uri'));
            $wroteMember = true;
        }

        if ($wroteMember) {
            $this->addSingleProperty('KIND', 'group');
        }
    }

    /**
     * This function maps the vCard "MEMBER" property to the JSContact "members" property
     *
     * @param ContactCard $card
     */
    public function getMembers(ContactCard $card)
    {
        if (!is_string($this->rawVCard) || $this->rawVCard === '') {
            return;
        }

        $members = array();
        $vcf     = preg_replace("/\r\n[ \t]/", '', $this->rawVCard);

        if (preg_match_all('/^MEMBER(?:;[^:]*)?:(.+)$/im', $vcf, $matches)) {
            foreach ($matches[1] as $value) {
                $uri = trim($value);
                if ($uri === '') {
                    continue;
                }
                $members[$uri] = true;
            }
        }

        if (!empty($members)) {
            $card->setMembers($members);
        }
    }

    /**
     * This function maps the vCard "CATEGORIES" property to the JSContact "keywords" property
     *
     * @param ContactCard $card
     */
    public function getKeywords(ContactCard $card)
    {
        $vCats = $this->vCard->CATEGORIES;
        if (!AdapterUtil::isSetAndNotNull($vCats) || empty($vCats)) {
            return;
        }

        $keywords = array();

        foreach ($vCats as $catProp) {
            if (!($catProp instanceof Property)) {
                continue;
            }
            $parts = $catProp->getParts();
            if (!is_array($parts) || empty($parts)) {
                $val = trim((string) $catProp);
                if ($val !== '') {
                    $keywords[$val] = true;
                }
                continue;
            }

            foreach ($parts as $p) {
                $p = trim((string) $p);
                if ($p !== '') {
                    $keywords[$p] = true;
                }
            }
        }

        if (!empty($keywords)) {
            $card->setKeywords($keywords);
        }
    }

    /**
     * This function maps the JSContact "keywords" property to the vCard CATEGORIES property
     *
     * @param ContactCard $card
     */
    public function setKeywords(ContactCard $card)
    {
        $keywords = $card->getKeywords();
        if (!is_array($keywords) || empty($keywords)) {
            return;
        }

        $values = array();
        foreach ($keywords as $kw => $flag) {
            if ($flag && is_string($kw) && $kw !== '') {
                $values[] = $kw;
            }
        }

        if (!empty($values)) {
            $this->vCard->add('CATEGORIES', $values);
        }
    }

    /**
     * This function maps the vCard "EXPERTISE", "HOBBY" and "INTEREST" properties to
     * the JSContact "personalInfo" property
     *
     * @param ContactCard $card
     */
    public function getPersonalInfo(ContactCard $card)
    {
        $info = array();

        $readProps = function ($propName, $kind) use (&$info) {
            $props = $this->vCard->{$propName};
            if (!AdapterUtil::isSetAndNotNull($props) || empty($props)) {
                return;
            }

            foreach ($props as $prop) {
                $value = trim((string) $prop);
                if ($value === '') {
                    continue;
                }

                $level = null;
                if (isset($prop['LEVEL'])) {
                    $level = Util::mapLevelFromVcard((string) $prop['LEVEL']);
                }

                $pi = new PersonalInformation($kind, $value);

                if ($level !== null) {
                    $pi->setLevel($level);
                }

                if (isset($prop['INDEX'])) {
                    $rawIndex = trim((string) $prop['INDEX']);
                    if ($rawIndex !== '' && ctype_digit($rawIndex)) {
                        $pi->setListAs((int) $rawIndex);
                    }
                }

                $info[] = $pi;
            }
        };

        $readProps('EXPERTISE', 'expertise');
        $readProps('HOBBY', 'hobby');
        $readProps('INTEREST', 'interest');

        if (!empty($info)) {
            $card->setPersonalInfo($info);
        }
    }

    /**
     * This function maps the JSContact "personalInfo" property to the vCard EXPERTISE, HOBBY, or INTEREST properties
     *
     * @param ContactCard $card
     */
    public function setPersonalInfo(ContactCard $card)
    {
        $info = $card->getPersonalInfo();
        if (!is_array($info) || empty($info)) {
            return;
        }

        foreach ($info as $pi) {
            if (!($pi instanceof PersonalInformation)) {
                continue;
            }

            $kind  = $pi->getKind();
            $value = $pi->getValue();
            if (!is_string($value) || $value === '') {
                continue;
            }

            if ($kind === 'expertise') {
                $propName = 'EXPERTISE';
            } elseif ($kind === 'hobby') {
                $propName = 'HOBBY';
            } elseif ($kind === 'interest') {
                $propName = 'INTEREST';
            } else {
                continue;
            }

            $params = array();

            $level = $pi->getLevel();
            if (is_string($level) && $level !== '') {
                $mapped = Util::mapLevelToVcard($level);
                if ($mapped !== null) {
                    $params['LEVEL'] = $mapped;
                }
            }

            $idx = $pi->getListAs();
            if (is_int($idx) && $idx >= 0) {
                $params['INDEX'] = (string) $idx;
            }

            $this->vCard->add($propName, $value, $params);
        }
    }

    /**
     * Build common vCard parameters for URI-based objects.
     *
     * Extracts mediaType, contexts (TYPE parameter), and pref from objects.
     * Used by media, directories, links, crypto keys, and scheduling addresses.
     *
     * @param object $obj The object to extract parameters from
     * @param mixed $id The map key/id for PROP-ID parameter
     * @return array<string, mixed> The vCard parameters
     */
    protected function buildCommonUriObjectParams($obj, $id = null)
    {
        $params = array();

        // MediaType
        if (method_exists($obj, 'getMediaType')) {
            $mt = $obj->getMediaType();
            if (is_string($mt) && $mt !== '') {
                $params['MEDIATYPE'] = $mt;
            }
        }

        // Contexts (TYPE parameter)
        $types = Util::contextsToVcardTypeParam($obj);
        if (!empty($types)) {
            $params['TYPE'] = $types;
        }

        // Preference
        $pref = Util::prefToVcardParam($obj);
        if ($pref !== null) {
            $params['PREF'] = $pref;
        }

        // PROP-ID
        if ($id !== null) {
            $params = Util::addPropIdParam($params, $id);
        }

        return $params;
    }

    /**
     * Preserve selected vCard parameters (ALTID, LANGUAGE) on the ContactCard
     * so they can be restored on export.
     *
     * Stored in properties['vCardParams'][propName][mapKey].
     *
     * @param ContactCard $card The contact card
     * @param string $propName vCard property name (e.g., 'NICKNAME', 'NOTE')
     * @param string $mapKey Map key/ID for the JSContact object
     * @param Property $prop vCard property object
     */
    protected function preserveVcardParams(ContactCard $card, $propName, $mapKey, $prop)
    {
        $params = array();

        if (isset($prop['ALTID'])) {
            $altId = trim((string) $prop['ALTID']);
            if ($altId !== '') {
                $params['ALTID'] = $altId;
            }
        }

        if (isset($prop['LANGUAGE'])) {
            $language = trim((string) $prop['LANGUAGE']);
            if ($language !== '') {
                $params['LANGUAGE'] = $language;
            }
        }

        if (empty($params) || $mapKey === null || $mapKey === '') {
            return;
        }

        $all = $card->getProperty('vCardParams');
        if (!is_array($all)) {
            $all = array();
        }

        if (!isset($all[$propName]) || !is_array($all[$propName])) {
            $all[$propName] = array();
        }

        $all[$propName][$mapKey] = $params;
        $card->setProperty('vCardParams', $all);
    }

    /**
     * Restore previously preserved vCard parameters from ContactCard::properties.
     *
     * @param ContactCard $card The contact card
     * @param string $propName vCard property name
     * @param string $mapKey Map key/ID for the JSContact object
     * @param array $params Existing parameters to merge with
     * @return array Merged parameters with preserved values
     */
    protected function restoreVcardParams(ContactCard $card, $propName, $mapKey, array $params = array())
    {
        $all = $card->getProperty('vCardParams');
        if (!is_array($all)) {
            return $params;
        }

        if (!isset($all[$propName]) || !is_array($all[$propName])) {
            return $params;
        }

        if (!isset($all[$propName][$mapKey]) || !is_array($all[$propName][$mapKey])) {
            return $params;
        }

        foreach ($all[$propName][$mapKey] as $name => $value) {
            if (!isset($params[$name]) && is_string($value) && $value !== '') {
                $params[$name] = $value;
            }
        }

        return $params;
    }
}
