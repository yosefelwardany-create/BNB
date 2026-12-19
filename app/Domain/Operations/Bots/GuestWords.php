<?php

declare(strict_types=1);

namespace App\Domain\Operations\Bots;

/**
 * Reads a guest's message for what the Operations board needs to know.
 *
 * Plain patterns, no model: a problem ("the shower is leaking", "no hot
 * water", "the wifi is not working"), a request to prepare something ("can we
 * check in early?", "we need a cot"), or a report that something is fixed
 * ("the plumber came, it works now"). English first; the commonest words in
 * Portuguese, Spanish, French, German, Italian and Dutch too, and the inbox's
 * own translation of a message is read as well when there is one.
 *
 * Deliberately cautious. A sentence that says everything is fine, or asks
 * whether something exists ("is there a hair dryer?"), is not a problem;
 * "it is not fixed" is not a fix. What is read is what is written: nothing is
 * inferred beyond the words.
 */
final class GuestWords
{
    /**
     * The problem categories: the label the card gets, its task kind, and how
     * it is named on the card.
     */
    public const PROBLEMS = [
        'safety' => ['name' => 'Safety', 'labels' => ['maintenance', 'safety'], 'kind' => 'maintenance'],
        'keys' => ['name' => 'Keys and access', 'labels' => ['keys'], 'kind' => 'maintenance'],
        'hot_water' => ['name' => 'Hot water', 'labels' => ['maintenance', 'hot water'], 'kind' => 'maintenance'],
        'plumbing' => ['name' => 'Plumbing', 'labels' => ['maintenance', 'plumbing'], 'kind' => 'maintenance'],
        'heating' => ['name' => 'Heating', 'labels' => ['maintenance', 'heating'], 'kind' => 'maintenance'],
        'air_conditioning' => ['name' => 'Air conditioning', 'labels' => ['maintenance', 'air conditioning'], 'kind' => 'maintenance'],
        'electrical' => ['name' => 'Electrical', 'labels' => ['maintenance', 'electrical'], 'kind' => 'maintenance'],
        'wifi' => ['name' => 'Wifi', 'labels' => ['wifi'], 'kind' => 'maintenance'],
        'appliance' => ['name' => 'Appliance', 'labels' => ['maintenance', 'appliance'], 'kind' => 'maintenance'],
        'pests' => ['name' => 'Pests', 'labels' => ['maintenance', 'pests'], 'kind' => 'maintenance'],
        'cleaning' => ['name' => 'Cleaning', 'labels' => ['cleaning'], 'kind' => 'cleaning'],
        'supplies' => ['name' => 'Supplies', 'labels' => ['supplies'], 'kind' => 'restocking'],
        'noise' => ['name' => 'Noise', 'labels' => ['noise'], 'kind' => 'custom'],
        'repair' => ['name' => 'Repair', 'labels' => ['maintenance'], 'kind' => 'maintenance'],
    ];

    /** The requests: how the card is named and the label it gets besides "guest request". */
    public const REQUESTS = [
        'early_check_in' => ['name' => 'Early check-in', 'label' => 'early check-in'],
        'late_checkout' => ['name' => 'Late check-out', 'label' => 'late check-out'],
        'late_arrival' => ['name' => 'Late arrival', 'label' => 'late arrival'],
        'extra_bed' => ['name' => 'Extra bed', 'label' => 'extra bed'],
        'cot' => ['name' => 'Cot', 'label' => 'cot'],
        'high_chair' => ['name' => 'High chair', 'label' => 'high chair'],
        'airport_pickup' => ['name' => 'Airport pickup', 'label' => 'airport pickup'],
        'luggage' => ['name' => 'Luggage storage', 'label' => 'luggage'],
    ];

    /** "It does not work", in the languages read. */
    private const FAILS = "(?:(?:doesn't|does not|don't|do not) seem to work|not working properly|not working|isn't working|aren't working|is not working|are not working|doesn't work|does not work|don't work|do not work|won't work|will not work|didn't work|stopped working|has stopped|have stopped|is broken|are broken|broke(?:n)?|not functioning|out of order|faulty|malfunction\w*|keeps? (?:turning|switching|cutting) off|won't turn on|doesn't turn on|won't switch on|doesn't switch on|not turning on|is dead|died|not responding"
        .'|n[aã]o funciona|n[aã]o est[aá] a funcionar|parou de funcionar|avariad[oa]s?|estragad[oa]s?|n[aã]o liga'
        .'|no funciona|dej[oó] de funcionar|est[aá] rot[oa]|est[aá]n rot[oa]s|estropead[oa]s?|averiad[oa]s?|no enciende'
        ."|ne marche pas|marche pas|ne fonctionne pas|fonctionne pas|en panne|cass[ée]e?s?|hors service|ne s'allume pas"
        .'|funktioniert nicht|geht nicht|kaputt|defekt|ausgefallen'
        .'|non funziona|[eè] rott[oa]|sono rott[ie]|guast[oa]|non si accende'
        .'|werkt niet|is kapot|is stuk|doet het niet)';

    /** "Everything is fine": a sentence saying this is not a complaint. */
    private const ALL_FINE = "~\b(?:no problems?|no issues?|all good|all fine|everything (?:is |was |'s )?(?:fine|good|great|perfect|ok|okay|working|lovely|amazing)|works? (?:fine|great|perfectly|well)|nothing (?:is |was )?(?:broken|wrong)|not a problem|tudo (?:bem|[oó]timo|perfeito)|sem problemas?|todo (?:bien|perfecto)|sin problemas?|tout (?:va bien|est parfait)|pas de probl[eè]me|alles (?:gut|bestens|perfekt|goed|prima)|kein problem|tutto (?:bene|perfetto)|nessun problema|geen probleem)\b~iu";

    /** "Urgent": any of these makes a problem urgent. */
    private const URGENT = '~\b(?:urgent\w*|emergenc\w*|asap|immediately|right now|straight away|dangerous|danger|urgente|emerg[eê]ncia|urg[eê]ncia|urgence|dringend|notfall|emergenza|spoed|noodgeval)\b~iu';

    /**
     * Problems that need no "not working" to be one ("the shower is leaking").
     *
     * @var array<string, list<string>>
     */
    private const PROBLEM_WORDS = [
        'safety' => [
            "\b(?:smell(?:s|ing)? (?:of |like )?gas|gas (?:smell|leak)|leaking gas|carbon monoxide|co alarm|(?:smoke|fire) alarm (?:is )?(?:going off|beeping|ringing|keeps)|there(?:'s| is) (?:a lot of )?smoke|full of smoke|smoke (?:coming|is coming)|on fire|caught fire|there(?:'s| is) a fire|sparks?|sparking|electric shock|got a shock|flood(?:ing|ed)?|water (?:is )?(?:everywhere|pouring|coming through|coming in through|dripping through)|ceiling (?:is )?(?:leaking|collapsed|falling|caving))\b",
            "(?:cheir[oa] a g[aá]s|fuga de g[aá]s|inunda[çc][aã]o|inundad[oa]|olor a gas|huele a gas|fuga de gas|inundaci[oó]n|odeur de gaz|fuite de gaz|inond[ée]e?|inondation|gasgeruch|riecht nach gas|gasleck|[uü]berschwemm\w*|odore di gas|puzza di gas|fuga di gas|allagat[oa]|gaslucht|ruikt naar gas|gaslek|overstroom\w*)",
        ],
        'keys' => [
            "\b(?:locked (?:ourselves |myself |us |me )?out|lock(?:ed)? (?:ourselves|myself) out|can(?:'t|not) get in(?:side|to)?|can't (?:open|unlock) the (?:door|lock|gate|lockbox|key ?box|safe)|cannot (?:open|unlock) the (?:door|lock|gate|lockbox|key ?box|safe)|unable to (?:get in|open the door)|lost (?:the |our |my )?keys?|(?:key|keys|code|door code|access code|pin|lock|lockbox|key ?box|smart lock|keypad|fob|key card) (?:is |are )?(?:not working|doesn't work|does not work|isn't working|won't work|is wrong|was wrong|wrong|stuck|jammed|broken|not accepted|rejected)|(?:key|keys) (?:won't|doesn't|does not) (?:turn|open|fit)|door (?:won't|doesn't|does not|will not) (?:open|lock|close|unlock)|can't lock the door|cannot lock the door)\b",
            '(?:n[aã]o (?:consigo|conseguimos) (?:entrar|abrir a porta)|perdi a chave|perdemos a chave|a chave n[aã]o|o c[oó]digo n[aã]o|c[oó]digo errado|no (?:puedo|podemos) (?:entrar|abrir la puerta)|la llave no|el c[oó]digo no|perd[ií](?:mos)? la llave|je ne (?:peux|parviens) pas (?:entrer|ouvrir la porte)|on ne peut pas entrer|la cl[ée] ne|le code ne|code incorrect|perdu la cl[ée]|wir kommen nicht (?:rein|hinein)|ich komme nicht (?:rein|hinein)|schl[uü]ssel (?:passt nicht|funktioniert nicht|verloren|klemmt)|code funktioniert nicht|t[uü]r (?:geht nicht auf|klemmt|l[aä]sst sich nicht)|non (?:riesco|riusciamo) a entrare|la chiave non|il codice non|perso la chiave|we kunnen niet (?:naar )?binnen|sleutel (?:werkt niet|kwijt|past niet)|code werkt niet)',
        ],
        'hot_water' => [
            "\b(?:no hot water|hot water (?:has |is )?(?:not working|isn't working|doesn't work|ran out|runs out|stopped|gone|off|cold)|(?:shower|tap|bath) water (?:is |'s )?(?:freezing|ice cold|cold)|water (?:is |'s )?(?:always|only) cold|(?:cold|freezing) (?:shower|showers)|shower (?:is |'s )?(?:cold|freezing))\b",
            "(?:sem [aá]gua quente|n[aã]o (?:h[aá]|tem|temos) [aá]gua quente|sin agua caliente|no (?:hay|tenemos) agua caliente|pas d'eau chaude|plus d'eau chaude|kein (?:warmes wasser|warmwasser|hei[sß]es wasser)|niente acqua calda|non c'[eè] acqua calda|senza acqua calda|geen warm water)",
        ],
        'plumbing' => [
            "\b(?:leak(?:s|ing|ed|y)?|dripping|drips|overflow(?:s|ing|ed)?|no (?:running )?water(?! bottles?| glass(?:es)?| jugs?)|(?:low|no|weak) water pressure|(?:toilet|loo|wc|drain|sink|shower|bath|bathtub|basin|pipe)s? (?:is |are |'s )?(?:blocked|clogged|backed up|overflowing|not draining)|(?:blocked|clogged) (?:toilet|loo|wc|drain|sink|shower|bath|pipe)s?|(?:won't|doesn't|does not|will not|not) (?:flush|flushing|drain|draining))\b",
            "(?:fuga de [aá]gua|est[aá] a pingar|a pingar|verte [aá]gua|entupid[oa]s?|sem [aá]gua|n[aã]o (?:h[aá]|tem) [aá]gua|gotea|goteando|fuga de agua|atascad[oa]s?|no (?:hay|sale) agua|sin agua|fuite|bouch[ée]e?s?|pas d'eau|undicht|tropft|verstopft|kein wasser|perdita d'acqua|perde acqua|gocciola|intasat[oa]|niente acqua|lekt|lekkage|verstopt|geen water)",
        ],
        'heating' => [
            "\b(?:(?:apartment|flat|room|house|bedroom|place) (?:is |'s )?(?:freezing|very cold|so cold|too cold|really cold|ice cold)|freezing (?:in here|inside|cold in|in the (?:apartment|flat|room|house|bedroom))|no heating|heating (?:is )?off)\b",
            '(?:sem aquecimento|sin calefacci[oó]n|pas de chauffage|keine heizung|niente riscaldamento|geen verwarming)',
        ],
        'air_conditioning' => [
            "\b(?:(?:apartment|flat|room|house|bedroom|place) (?:is |'s )?(?:boiling|very hot|so hot|too hot|really hot|unbearably hot)|no (?:air ?con|aircon|a/?c|air conditioning))\b",
            '(?:sem ar condicionado|sin aire acondicionado|pas de climatisation|keine klimaanlage|niente aria condizionata|geen airco)',
        ],
        'electrical' => [
            "\b(?:no power|no electricity|power (?:cut|outage|failure|is out|went out|is off|keeps going)|electricity (?:is |has )?(?:off|out|cut|gone)|black ?out(?! blinds?| curtains?| shades?)|(?:fuse|fuses|breaker|circuit breaker|trip switch)(?: box)? (?:has |have |keeps |is )?(?:tripped|blown|tripping|blew|gone)|(?:bulb|bulbs|light bulb) (?:has |have |is |are )?(?:blown|blew|gone|out))\b",
            '(?:sem luz|sem eletricidade|sem electricidade|falta de luz|foi a luz|sin luz|sin electricidad|apag[oó]n|se fue la luz|plus de courant|pas de courant|pas d.[ée]lectricit[ée]|coupure de courant|kein strom|stromausfall|niente corrente|senza corrente|manca la corrente|geen stroom|stroomstoring)',
        ],
        'wifi' => [
            "\b(?:no (?:wi-?fi|internet)(?! password| code| name| details| info\w*| login)|can(?:'t|not) connect to (?:the )?(?:wi-?fi|internet|network)|unable to connect|(?:wi-?fi|internet|connection) (?:is |'s |are |keeps )?(?:still |really |very |so |too |quite |a bit |extremely |always )?(?:down|slow|weak|unstable|patchy|dropping|disconnecting|cutting out|off)|(?:wi-?fi )?password (?:is |'s )?(?:wrong|not working|doesn't work|incorrect))\b",
            "(?:sem (?:wi-?fi|internet)|sin (?:wi-?fi|internet)|pas (?:de |d')(?:wi-?fi|internet)|kein (?:wlan|internet|wi-?fi)|niente (?:wi-?fi|internet)|geen (?:wifi|internet))",
        ],
        'pests' => [
            "\b(?:cockroach(?:es)?|roach(?:es)?|bed ?bugs?|bugs in (?:the )?(?:bed|room|kitchen|bathroom|apartment|flat)|ants|mouse|mice|rats?|rodents?|insects|fleas|wasps? nest|termites)\b",
            '(?:baratas?|formigas|ratos|ratazanas?|percevejos|cucarachas?|hormigas|ratones|chinches|cafards?|blattes?|fourmis|souris|punaises de lit|kakerlaken?|ameisen|m[aä]use|bettwanzen|scarafaggi|formiche|topi|cimici|kakkerlakken|mieren|muizen|bedwantsen)',
        ],
        'cleaning' => [
            "\b(?:dirty|filthy|not clean|wasn't clean|weren't clean|isn't clean|aren't clean|unclean|not been cleaned|wasn't cleaned|stain(?:s|ed)|hairs? (?:in|on|everywhere|all over)|dusty|smells? (?:bad|awful|terrible|horrible|disgusting|of (?:smoke|sewage|mou?ld|urine|damp))|bad smell|stinks|mou?ldy|mou?ld (?:in|on)|(?:rubbish|trash|garbage|bins?) (?:was |were |is |are )?(?:left|everywhere|not emptied|full|overflowing)|crumbs|sticky)\b",
            '(?:suj[oa]s?|sujidade|nojent[oa]|manchad[oa]s?|cheira mal|mau cheiro|bolor|lixo (?:cheio|n[aã]o)|suci[oa]s?|huele mal|mal olor|moho|basura (?:llena|sin)|(?:c.est |est |sont |tr[eè]s )sales?|tach[ée]e?s?|[cç]a sent mauvais|mauvaise odeur|moisissure|schmutzig|dreckig|flecken|stinkt|schimmel|sporc[oa]|sporchi|macchiat[oa]|puzza|cattivo odore|muffa|(?:is |zijn |erg )vies|smerig|vlekken)',
        ],
        'supplies' => [
            "\b(?:no|ran out of|run out of|running out of|out of|need (?:more|some|extra|new|clean)|needs? (?:more|extra)|missing|there (?:is|are|was|were) no|could (?:we|i) (?:have|get) (?:more|some|extra)|can (?:we|i) (?:have|get) (?:more|some|extra)|any (?:more|extra|spare))\s+(?:\w+\s+){0,2}?(?:toilet (?:paper|roll)s?|loo rolls?|towels?|soap|shampoo|conditioner|shower gel|body wash|(?:bed )?sheets|bedding|bed linen|linen|pillows?|blankets?|duvets?|coffee(?: pods| capsules)?|capsules|pods|tea bags|sugar|(?:dish(?:washing)?|washing up) (?:soap|liquid)|sponges?|(?:bin|trash|garbage|rubbish) bags|tissues|hangers|detergent|dishwasher tablets|toiletries)\b",
            '(?:(?:n[aã]o h[aá]|n[aã]o tem|sem|falta|faltam|precisamos de|mais) (?:\w+ ){0,2}?(?:papel higi[eé]nico|toalhas|sabonete|champ[oô]|len[cç][oó]is|almofadas|cobertores|c[aá]psulas)|(?:no hay|sin|falta|faltan|necesitamos|m[aá]s) (?:\w+ ){0,2}?(?:papel higi[eé]nico|toallas|jab[oó]n|champ[uú]|s[aá]banas|almohadas|mantas|c[aá]psulas)|(?:pas de|plus de|manque|il manque|besoin de|encore des?) (?:\w+ ){0,2}?(?:papier toilette|serviettes|savon|shampo(?:o|ing)|draps|oreillers|couvertures|capsules)|(?:kein|keine|fehlt|fehlen|brauchen|mehr) (?:\w+ ){0,2}?(?:toilettenpapier|klopapier|handt[uü]cher|seife|shampoo|bettw[aä]sche|kissen|decken|kapseln)|(?:non c.[eè]|non ci sono|manca|mancano|senza|servono|abbiamo bisogno di|altri|altre) (?:\w+ ){0,2}?(?:carta igienica|asciugamani|sapone|shampoo|lenzuola|cuscini|coperte|capsule)|(?:geen|nodig|meer) (?:\w+ ){0,2}?(?:wc-papier|toiletpapier|handdoeken|zeep|shampoo|lakens|kussens|dekens|cupjes))',
        ],
        'noise' => [
            "\b(?:noisy|too loud|very loud|so loud|really loud|loud (?:music|party|neighbou?rs?|noise|people|bar)|noise (?:from|outside|upstairs|downstairs|next door|all night|at night|in the street)|can't sleep (?:because|with the|due to)|party (?:next door|upstairs|downstairs|in the building)|construction (?:noise|work|works)|building works)\b",
            '(?:barulh\w*|ru[ií]do\w*|ruidos\w*|bruit\w*|bruyant\w*|l[aä]rm|zu laut|sehr laut|rumor[ei]|rumoros\w*|herrie|lawaai\w*)',
        ],
    ];

    /**
     * Things that are a problem only with a "not working" word beside them.
     *
     * @var array<string, string>
     */
    private const SUBJECTS = [
        'keys' => '(?:keys?|door|lock|lockbox|key ?box|keypad|smart lock|code|gate|intercom|buzzer|fob|chave|fechadura|porta|c[oó]digo|llave|cerradura|puerta|c[oó]digo|cl[ée]|serrure|porte|code|schl[uü]ssel|schloss|t[uü]r|code|chiave|serratura|porta|codice|sleutel|slot|deur)',
        'hot_water' => "(?:hot water|boiler|water heater|geyser|esquentador|caldeira|termoacumulador|calentador|termo|chauffe-eau|ballon d'eau chaude|boiler|durchlauferhitzer|warmwasser|scaldabagno|caldaia|boiler)",
        'plumbing' => '(?:toilet|loo|wc|flush|drain|sink|tap|faucet|shower|bath|bathtub|basin|pipe|plumbing|sanita|autoclismo|torneira|chuveiro|ralo|lavat[oó]rio|inodoro|v[aá]ter|cisterna|grifo|ducha|desag[uü]e|lavabo|toilettes?|chasse|robinet|douche|[ée]vier|lavabo|klo|sp[uü]lung|wasserhahn|dusche|abfluss|waschbecken|wc|sciacquone|rubinetto|doccia|scarico|lavandino|kraan|douche|afvoer|wastafel)',
        'heating' => '(?:heating|heater|heaters|radiators?|central heating|thermostat|aquecimento|aquecedor|radiador|calefacci[oó]n|calefactor|radiador|chauffage|radiateur|heizung|heizk[oö]rper|thermostat|riscaldamento|termosifon[ei]|stufa|verwarming|kachel|radiator)',
        'air_conditioning' => '(?:air ?con\w*|aircon|a/?c|air conditioning|air conditioner|ar condicionado|aire acondicionado|climatisation|clim|climatiseur|klimaanlage|klima|aria condizionata|condizionatore|airco)',
        'electrical' => '(?:lights?|lamps?|bulbs?|sockets?|outlets?|plugs?|power|electricity|switch(?:es)?|fuse|luz|luzes|l[aâ]mpada|tomada|interruptor|luces|bombilla|enchufe|lumi[eè]re|lampe|ampoule|prise|interrupteur|licht|lampe|gl[uü]hbirne|steckdose|schalter|luce|luci|lampadina|presa|interruttore|licht|lamp|stopcontact|schakelaar)',
        'wifi' => '(?:wi-?fi|wlan|internet|router|wireless|r[ée]seau|netz|rete|netwerk)',
        'appliance' => '(?:fridge|refrigerator|freezer|oven|stove|hob|cooker|microwave|dishwasher|washing machine|washer|dryer|tumble dryer|kettle|coffee (?:machine|maker)|nespresso|toaster|tv|television|telly|smart tv|hair ?dryer|iron|extractor(?: fan)?|cooker hood|fan|frigor[ií]fico|geladeira|congelador|forno|fog[aã]o|placa|micro-?ondas|m[aá]quina de (?:lavar|caf[eé]|secar)|chaleira|torradeira|televis[aã]o|televisor|secador|ferro|nevera|horno|cocina|vitrocer[aá]mica|lavavajillas|lavadora|secadora|cafetera|tostadora|tele|plancha|r[ée]frig[ée]rateur|frigo|cong[ée]lateur|plaque|micro-onde|lave-vaisselle|lave-linge|s[eè]che-linge|cafeti[eè]re|bouilloire|grille-pain|t[ée]l[ée]|t[ée]l[ée]vision|s[eè]che-cheveux|fer [aà] repasser|k[uü]hlschrank|gefrierschrank|backofen|ofen|herd|kochfeld|mikrowelle|sp[uü]lmaschine|geschirrsp[uü]ler|waschmaschine|trockner|kaffeemaschine|wasserkocher|toaster|fernseher|f[oö]hn|b[uü]geleisen|frigorifero|congelatore|forno|piano cottura|fornello|microonde|lavastoviglie|lavatrice|asciugatrice|macchina del caff[eè]|bollitore|tostapane|televisore|tv|asciugacapelli|phon|ferro da stiro|koelkast|vriezer|oven|kookplaat|fornuis|magnetron|vaatwasser|wasmachine|droger|koffiezetapparaat|waterkoker|broodrooster|televisie|f[oö]hn|strijkijzer)',
    ];

    /** A generic "this is broken" with no category, for anything else in the flat. */
    private const REPAIR = "\b(?:broken|is broken|are broken|(?:doesn't|does not|don't|do not) seem to work|not working|isn't working|doesn't work|does not work|stopped working|out of order|fell off|falling off|came off|come off|cracked|shattered|damaged|is loose|are loose|wobbly|is stuck|are stuck|jammed|won't (?:open|close|shut|lock|turn on|switch on|start)|doesn't (?:open|close|shut|lock|turn on|switch on|start)|avariad[oa]|estragad[oa]|partid[oa]|n[aã]o funciona|roto|rota|no funciona|cass[ée]e?|ne (?:marche|fonctionne) pas|kaputt|defekt|funktioniert nicht|rott[oa]|non funziona|kapot|stuk|werkt niet)\b";

    /** Somebody saying they are not working ("I'm not working this week"), which is not a fault. */
    private const PEOPLE_NOT_WORKING = "~\b(?:i'?m|i am|we'?re|we are|you'?re|you are|they'?re|they are|he'?s|she'?s|he is|she is)\s+(?:not working|broken|stuck|jammed|damaged)\b~iu";

    /** Travel trouble ("our flight is delayed", "the taxi broke down") is not the flat's. */
    private const TRAVEL = '~\b(?:flight|plane|airline|train|bus|taxi|uber|car|rental car|ferry|airport|metro|subway|voo|vuelo|vol|flug|volo|vlucht)\b~iu';

    /** Saying something is not there, but asking for it rather than reporting it gone ("no towels?" is still read as supplies). */
    private const NOT_REQUESTS = "~\b(?:don't need|do not need|no need for|won't need|will not need|not necessary|doesn't need|does not need|without (?:a |an )?(?:cot|crib|extra bed|high chair)|n[aã]o (?:precisamos|[eé] necess[aá]rio)|no (?:necesitamos|hace falta)|pas besoin|brauchen kein|non (?:serve|abbiamo bisogno)|niet nodig)\b~iu";

    /** A request already met: "the cot was perfect, thank you". */
    private const ALREADY_MET = "~\b(?:was (?:great|perfect|lovely|ready)|were (?:great|perfect|lovely|ready)|is (?:great|perfect|lovely)|thank(?:s| you) for (?:the|arranging|setting|letting)|worked (?:out|well|perfectly))\b~iu";

    /** @var array<string, list<string>> */
    private const REQUEST_WORDS = [
        'early_check_in' => [
            "\b(?:early check[- ]?in|check[- ]?in early|checking in early|check in earlier|earlier check[- ]?in|arrive early|arriving early|arrive earlier|arrive in the morning|get in early|come in early|access (?:the (?:apartment|flat|place) )?early)\b",
            '(?:check[- ]?in (?:antecipado|mais cedo|cedo)|entrada antecipada|chegar mais cedo|chegar cedo|entrada anticipada|check[- ]?in (?:anticipado|temprano)|llegar (?:m[aá]s )?temprano|arriv[ée]e anticip[ée]e|arriver plus t[oô]t|check[- ]?in anticip[ée]|fr[uü]her (?:einchecken|anreisen|ankommen)|fr[uü]her check[- ]?in|fr[uü]hes einchecken|check[- ]?in anticipato|arrivare prima|arrivo anticipato|eerder (?:inchecken|aankomen)|vroeg inchecken)',
        ],
        'late_checkout' => [
            "\b(?:late check[- ]?out|check[- ]?out late|checking out late|check out later|later check[- ]?out|leave later|leave late|stay (?:a bit |a little |a few hours )?longer on (?:the|our) last day|extend (?:the|our) check[- ]?out)\b",
            '(?:check[- ]?out (?:tardio|mais tarde|tarde)|sa[ií]da tardia|sair mais tarde|salida tard[ií]a|check[- ]?out (?:tard[ií]o|tarde|m[aá]s tarde)|salir m[aá]s tarde|d[ée]part tardif|partir plus tard|check[- ]?out tardif|sp[aä]ter (?:auschecken|abreisen)|sp[aä]ter(?:er)? check[- ]?out|sp[aä]tes auschecken|check[- ]?out posticipato|check[- ]?out (?:in ritardo|pi[uù] tardi)|partire pi[uù] tardi|later uitchecken|laat uitchecken)',
        ],
        'late_arrival' => [
            "\b(?:arrive late|arriving late|late arrival|arrive (?:very |quite |rather )?late|get (?:there|in) late|late check[- ]?in|check[- ]?in late|arrive after (?:midnight|\d{1,2}(?::\d{2})? ?(?:pm|h))|(?:land|landing|arrive|arriving|get in|getting in|flight (?:lands|arrives)) (?:at|around|about) (?:2[0-3]|0[0-3])[:.h]?\d{0,2}|(?:land|landing|arrive|arriving) (?:at|around|about) (?:9|10|11)(?::\d{2})? ?pm|after midnight|late at night|late in the evening)\b",
            '(?:chegar tarde|chegada tardia|chegamos tarde|check[- ]?in tardio|llegar tarde|llegada tard[ií]a|llegamos tarde|arriver tard|arriv[ée]e tardive|arriverons tard|sp[aä]t ankommen|sp[aä]te (?:anreise|ankunft)|kommen sp[aä]t an|arrivare tardi|arrivo tardi|arriveremo tardi|laat aankomen|laat aankomst)',
        ],
        'extra_bed' => [
            "\b(?:extra bed|additional bed|another bed|spare bed|rollaway|roll-away|(?:make up|prepare|set up|open) the sofa ?bed|sofa ?bed (?:made up|ready|prepared)|(?:make up|prepare) (?:the )?(?:second|extra|spare) bed)\b",
            '(?:cama extra|cama adicional|cama suplet[oó]ria|cama supletoria|lit suppl[ée]mentaire|lit d.appoint|zus[aä]tzliches bett|zustellbett|extrabett|letto aggiuntivo|letto extra|letto in pi[uù]|extra bed|bijzetbed)',
        ],
        'cot' => [
            "\b(?:cot|cots|crib|cribs|baby bed|travel cot|pack ?(?:n|and|'n') ?play|bassinet)\b",
            '(?:ber[cç]o|cuna|lit (?:pour )?b[ée]b[ée]|lit parapluie|babybett|kinderbett|reisebett|culla|lettino|kinderbedje|babybedje|campingbedje)',
        ],
        'high_chair' => [
            "\b(?:high ?chairs?|baby chair|booster seat)\b",
            '(?:cadeira de (?:beb[eé]|papa|refei[cç][aã]o)|cadeirinha|trona|silla alta|chaise haute|hochstuhl|kinderhochstuhl|seggiolone|kinderstoel)',
        ],
        'airport_pickup' => [
            "\b(?:airport (?:pick ?-?up|transfer|taxi|shuttle|collection|run)|pick (?:us|me) up (?:from|at) the airport|collect (?:us|me) (?:from|at) the airport|transfer (?:from|to) the airport|(?:pick ?-?up|transfer|taxi|shuttle) (?:from|at) the airport|(?:book|arrange|organi[sz]e) (?:a |us a )?(?:taxi|transfer|driver|pick ?-?up))\b",
            '(?:transfer (?:do|desde o|para o) aeroporto|recolha no aeroporto|buscar(?:-nos)? ao aeroporto|traslado (?:desde el|del|al) aeropuerto|recogida en el aeropuerto|recogernos en el aeropuerto|navette (?:de |depuis |pour )?l.a[ée]roport|transfert (?:depuis|de|vers) l.a[ée]roport|nous chercher [aà] l.a[ée]roport|flughafentransfer|abholung vom flughafen|vom flughafen abholen|transfer dall.aeroporto|prenderci all.aeroporto|navetta (?:dall|per l).aeroporto|ophalen (?:van|op) (?:het |de )?(?:luchthaven|vliegveld)|vervoer (?:van|naar) (?:de )?luchthaven)',
        ],
        'luggage' => [
            "\b(?:(?:leave|store|drop(?: off)?|keep|stash) (?:our |my |the )?(?:bags|luggage|suitcases|backpacks)|luggage (?:storage|drop)|bag (?:storage|drop)|(?:bags|luggage|suitcases) (?:early|before check[- ]?in|after check[- ]?out))\b",
            '(?:deixar (?:as |as nossas )?(?:malas|bagagens)|guardar (?:as )?(?:malas|bagagens)|dejar (?:las |nuestras )?(?:maletas|mochilas|equipaje)|guardar (?:las )?(?:maletas|equipaje)|d[ée]poser (?:nos |les )?bagages|laisser (?:nos |les )?(?:bagages|valises)|consigne [aà] bagages|gep[aä]ck (?:abstellen|lassen|aufbewahren|unterstellen)|koffer (?:abstellen|lassen|unterstellen)|lasciare (?:i |le )?(?:bagagli|valigie)|deposito bagagli|bagage (?:achterlaten|kwijt|opslaan)|koffers (?:achterlaten|kwijt))',
        ],
    ];

    /** Luggage after leaving, rather than before arriving. */
    private const AFTER_CHECKOUT = "~\b(?:after (?:check[- ]?out|checkout|we check out|we leave|leaving)|on (?:the|our) last day|when we leave|before (?:our|the) (?:flight|train|bus) home|depois do check[- ]?out|despu[ée]s del check[- ]?out|apr[eè]s le check[- ]?out|nach dem check[- ]?out|dopo il check[- ]?out|na het uitchecken)\b~iu";

    /** "It is fixed", "works now", in the languages read. */
    private const DONE_WORDS = "\b(?:(?:is|are|'s|has been|have been|got|was|were|it's|now|all)\s+(?:all\s+|now\s+)?(?:fixed|repaired|sorted(?: out)?|resolved|working(?: again| now| fine| perfectly| properly)|back on|back to normal|fine now|ok now|okay now|good now)|(?:works|working) (?:again|now|fine now|perfectly now|properly now)|(?:plumber|technician|electrician|engineer|repairman|handyman|cleaner|cleaners|someone|somebody|maintenance|your (?:team|colleague|guy)) (?:came|has come|fixed|sorted|repaired|has fixed|have fixed|has sorted|has repaired|was here|were here|came by)|(?:problem|issue|leak) (?:is |has |was )?(?:been )?(?:solved|resolved|gone|fixed)|(?:it|everything) (?:is |has |was )?(?:been )?(?:solved|resolved|fixed)|no longer (?:leaking|broken|an issue|a problem|dripping|cold|working badly)|stopped (?:leaking|dripping)|we found (?:the )?(?:key|keys|code|switch|lockbox|key ?box)|thank(?:s| you) for (?:fixing|sorting|repairing)|never ?mind|false alarm|all good now|figured it out|managed to (?:fix|sort|get it working|open|get in))\b"
        .'|(?:j[aá] funciona|j[aá] est[aá] a funcionar|j[aá] est[aá] (?:arranjad|reparad|resolvid)\w*|j[aá] foi (?:arranjad|reparad|resolvid)\w*|voltou a funcionar|ya funciona|ya est[aá] (?:arreglad|reparad|solucionad)\w*|vuelve a funcionar|volvi[oó] a funcionar|[cç]a (?:re)?marche|[cç]a fonctionne|fonctionne (?:[aà] nouveau|maintenant|de nouveau)|c.est (?:r[ée]par[ée]|r[ée]solu|bon maintenant)|funktioniert (?:wieder|jetzt)|geht wieder|ist (?:repariert|behoben)|wurde (?:repariert|behoben)|funziona (?:di nuovo|ora|adesso)|[eè] stat[oa] (?:riparat|risolt|sistemat)\w*|werkt (?:weer|nu)|is (?:gerepareerd|opgelost)|doet het weer)';

    /** "It is not fixed", "will be fixed": not a fix. */
    private const NOT_DONE = "~\b(?:not|n't|never|still|yet to be|will be|to be|get it|have it|has to be|needs to be|ainda n[aã]o|todav[ií]a no|a[uú]n no|toujours pas|pas encore|immer noch nicht|noch nicht|ancora non|non ancora|nog steeds niet|nog niet)\b~iu";

    /**
     * What a fix is about, for finding the card it closes.
     *
     * @var array<string, string>
     */
    private const DONE_SUBJECTS = [
        'safety' => '(?:gas|smoke|fire|flood\w*|g[aá]s|fumo|humo|fum[ée]e|rauch|inunda\w*|inond\w*)',
        'keys' => '(?:keys?|door|lock|code|lockbox|key ?box|gate|get in|chave|porta|c[oó]digo|llave|puerta|cl[ée]|porte|schl[uü]ssel|t[uü]r|chiave|codice|sleutel|deur)',
        'hot_water' => '(?:hot water|boiler|water heater|shower is warm|[aá]gua quente|esquentador|agua caliente|calentador|eau chaude|warmwasser|warmes wasser|acqua calda|warm water)',
        'plumbing' => '(?:shower|toilet|loo|wc|sink|tap|faucet|leak\w*|drain|pipe|plumber|flush\w*|water pressure|chuveiro|sanita|torneira|canalizador|ducha|grifo|inodoro|fontanero|douche|robinet|plombier|dusche|wasserhahn|klempner|doccia|rubinetto|idraulico|kraan|loodgieter)',
        'heating' => '(?:heating|heater|radiator\w*|aquecimento|aquecedor|calefacci[oó]n|chauffage|radiateur|heizung|riscaldamento|verwarming)',
        'air_conditioning' => '(?:air ?con\w*|aircon|a/?c|air conditioning|ar condicionado|aire acondicionado|climatisation|clim|klimaanlage|aria condizionata|airco)',
        'electrical' => '(?:power|electricity|lights?|fuse|socket|electrician|luz|eletricidade|electricidad|[ée]lectricit[ée]|courant|strom|corrente|stroom)',
        'wifi' => '(?:wi-?fi|internet|router|wlan|connection|r[ée]seau|netz|rete|netwerk)',
        'appliance' => '(?:fridge|oven|stove|hob|cooker|microwave|dishwasher|washing machine|dryer|kettle|coffee machine|tv|television|hair ?dryer|frigor[ií]fico|forno|fog[aã]o|nevera|horno|lavadora|frigo|k[uü]hlschrank|ofen|herd|waschmaschine|frigorifero|lavatrice|koelkast|wasmachine)',
        'pests' => '(?:cockroach\w*|roach\w*|ants|mice|mouse|rats?|bugs|pest control|exterminator|baratas?|cucarachas?|cafards?|kakerlaken?|scarafaggi)',
        'cleaning' => '(?:clean\w*|limp\w*|propre|nettoy\w*|sauber|gereinigt|pulit\w*|schoon)',
        'supplies' => '(?:towels?|toilet paper|loo roll|soap|shampoo|sheets|coffee|capsules|toalhas|toallas|serviettes|handt[uü]cher|asciugamani|handdoeken)',
        'noise' => '(?:noise|quiet|loud|music|party|barulho|ruido|bruit|l[aä]rm|rumore|herrie)',
    ];

    /**
     * Everything the message says, merged across its texts (the words as
     * written, the inbox's translation): one signal per problem category and
     * request type, the first text's sentence kept.
     *
     * @return list<GuestSignal>
     */
    public static function read(string ...$texts): array
    {
        $found = [];
        $settled = [];

        foreach ($texts as $text) {
            [$signals, $fixed] = self::readOne($text);
            $settled = [...$settled, ...$fixed];

            foreach ($signals as $signal) {
                $found[$signal->type.':'.($signal->key ?? '*')] ??= $signal;
            }
        }

        // Something reported and then said to be fixed ("the shower was
        // leaking but it is fixed now") is not a new problem.
        foreach (array_unique($settled) as $category) {
            unset($found[GuestSignal::PROBLEM.':'.$category]);
        }

        $problems = array_filter($found, static fn (GuestSignal $s): bool => $s->type === GuestSignal::PROBLEM);

        foreach ($found as $key => $signal) {
            if ($signal->type !== GuestSignal::DONE) {
                continue;
            }

            // Fixed and then broken again in the same message ("the plumber
            // came, but it is still leaking"): the problem stands. A fix that
            // does not say what was fixed decides nothing while the same
            // message reports a problem.
            if ($signal->key === null ? $problems !== [] : isset($problems[GuestSignal::PROBLEM.':'.$signal->key])) {
                unset($found[$key]);
            }
        }

        return array_values($found);
    }

    /**
     * One text's signals, and the problem categories a later sentence of it
     * said were fixed.
     *
     * @return array{0: list<GuestSignal>, 1: list<string>}
     */
    private static function readOne(string $text): array
    {
        $signals = [];
        $settled = [];

        $previousSubject = null;

        foreach (self::sentences($text) as $sentence) {
            $subject = self::subjectOf($sentence);
            $done = self::doneIn($sentence, str_ends_with($sentence, '?'));

            if ($done !== null) {
                foreach ($signals as $index => $signal) {
                    if ($signal->type === GuestSignal::PROBLEM && ($done->key === null || $done->key === $signal->key)) {
                        $settled[] = (string) $signal->key;
                        unset($signals[$index]);
                    }
                }

                $signals[] = $done;

                continue;
            }

            foreach ([...self::problemsIn($sentence), ...self::requestsIn($sentence)] as $signal) {
                // "Where is the hair dryer? It does not seem to work": the
                // "it" is the thing the sentence before was about.
                if ($signal->key === 'repair' && $subject === null && $previousSubject !== null
                    && preg_match('~\\b(?:it|this|that|they|these|those)\\b~iu', $sentence) === 1) {
                    $signal = new GuestSignal(GuestSignal::PROBLEM, $previousSubject, $sentence, $signal->urgent);
                }

                $signals[] = $signal;
            }

            $previousSubject = $subject ?? $previousSubject;
        }

        return [array_values($signals), $settled];
    }

    /** The first thing in the flat a sentence names (the hair dryer, the shower), if any. */
    private static function subjectOf(string $sentence): ?string
    {
        foreach (self::SUBJECTS as $category => $subject) {
            if (preg_match('~\\b'.$subject.'\\b~iu', $sentence) === 1) {
                return $category;
            }
        }

        return null;
    }

    /**
     * The message cut into sentences, and at "but", so "the flat is lovely
     * but the shower leaks" is two things.
     *
     * @return list<string>
     */
    public static function sentences(string $text): array
    {
        $text = self::normalise($text);
        $parts = preg_split(
            '/(?<=[.!?])\s+|\n+|;\s*|\s+-\s+|\s+(?:but|however|although|though|pero|mas|aber|maar|ma|per[oò]|sin embargo|cependant|jedoch|tuttavia)\s+/iu',
            $text,
        ) ?: [];

        return array_values(array_filter(array_map('trim', $parts), static fn (string $part): bool => mb_strlen($part) > 2));
    }

    public static function normalise(string $text): string
    {
        $text = str_replace(["\u{2019}", "\u{2018}", "\u{02BC}", '`'], "'", $text);
        $text = str_replace(["\u{201C}", "\u{201D}"], '"', $text);
        $text = (string) preg_replace('/[ \t]+/u', ' ', $text);

        return trim($text);
    }

    /**
     * @return list<GuestSignal>
     */
    private static function problemsIn(string $sentence): array
    {
        if (preg_match(self::ALL_FINE, $sentence) === 1 || preg_match(self::PEOPLE_NOT_WORKING, $sentence) === 1) {
            return [];
        }

        $urgent = preg_match(self::URGENT, $sentence) === 1;
        $found = [];

        foreach (self::PROBLEM_WORDS as $category => $patterns) {
            foreach ($patterns as $pattern) {
                if (preg_match('~'.$pattern.'~iu', $sentence) === 1) {
                    $found[$category] = true;

                    break;
                }
            }
        }

        foreach (self::SUBJECTS as $category => $subject) {
            if (isset($found[$category])) {
                continue;
            }

            $fails = self::FAILS;

            if (preg_match('~\b'.$subject.'\b.{0,60}?'.$fails.'~iu', $sentence) === 1
                || preg_match('~'.$fails.'.{0,40}?\b'.$subject.'\b~iu', $sentence) === 1) {
                $found[$category] = true;
            }
        }

        // Hot water is plumbing too, but the card is about the hot water.
        if (isset($found['hot_water'])) {
            unset($found['plumbing']);
        }

        // A gas smell is not a cleaning problem, and a safety problem is
        // the card: whatever else the sentence says is part of it.
        if (isset($found['safety'])) {
            $found = ['safety' => true];
            $urgent = true;
        }

        // Somebody locked out is waiting outside.
        if (isset($found['keys']) && preg_match("~\b(?:locked (?:ourselves |myself |us |me )?out|can(?:'t|not) get in|unable to get in|n[aã]o (?:consigo|conseguimos) entrar|no (?:puedo|podemos) entrar|ne (?:peux|parviens) pas entrer|kommen nicht (?:rein|hinein)|non (?:riesco|riusciamo) a entrare|niet (?:naar )?binnen)~iu", $sentence) === 1) {
            $urgent = true;
        }

        // "We need more towels" is supplies; "we don't need towels" is not.
        if (isset($found['supplies']) && preg_match(self::NOT_REQUESTS, $sentence) === 1) {
            unset($found['supplies']);
        }

        if ($found === [] && preg_match('~'.self::REPAIR.'~iu', $sentence) === 1 && preg_match(self::TRAVEL, $sentence) !== 1) {
            $found['repair'] = true;
        }

        return array_map(
            static fn (string $category): GuestSignal => new GuestSignal(GuestSignal::PROBLEM, $category, $sentence, $urgent),
            array_keys($found),
        );
    }

    /**
     * @return list<GuestSignal>
     */
    private static function requestsIn(string $sentence): array
    {
        if (preg_match(self::NOT_REQUESTS, $sentence) === 1 || preg_match(self::ALREADY_MET, $sentence) === 1) {
            return [];
        }

        $signals = [];

        foreach (self::REQUEST_WORDS as $type => $patterns) {
            foreach ($patterns as $pattern) {
                if (preg_match('~'.$pattern.'~iu', $sentence) === 1) {
                    $signals[] = new GuestSignal(
                        GuestSignal::REQUEST,
                        $type,
                        $sentence,
                        aboutDeparture: $type === 'late_checkout'
                            || ($type === 'luggage' && preg_match(self::AFTER_CHECKOUT, $sentence) === 1),
                    );

                    break;
                }
            }
        }

        return $signals;
    }

    private static function doneIn(string $sentence, bool $isQuestion): ?GuestSignal
    {
        if ($isQuestion || preg_match('~'.self::DONE_WORDS.'~iu', $sentence, $match, PREG_OFFSET_CAPTURE) !== 1) {
            return null;
        }

        // "It is still not working now", "it will be fixed tomorrow": the
        // few words just before the fix say whether it is one.
        $start = mb_strlen(substr($sentence, 0, (int) $match[0][1]));
        $lead = mb_substr($sentence, max(0, $start - 16), min($start, 16));

        if (preg_match(self::NOT_DONE, $lead) === 1) {
            return null;
        }

        foreach (self::DONE_SUBJECTS as $category => $subject) {
            if (preg_match('~\b'.$subject.'\b~iu', $sentence) === 1) {
                return new GuestSignal(GuestSignal::DONE, $category, $sentence);
            }
        }

        return new GuestSignal(GuestSignal::DONE, null, $sentence);
    }

    /** The guest's sentence as a short quote for a card. */
    public static function excerpt(string $sentence, int $length = 90): string
    {
        $sentence = trim((string) preg_replace('/\s+/u', ' ', $sentence));

        return mb_strlen($sentence) > $length ? rtrim(mb_substr($sentence, 0, $length - 3)).'...' : $sentence;
    }
}
