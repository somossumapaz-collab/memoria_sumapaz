/* Datos editoriales separados para navidad-v2.html */

const VEREDAS = {
  "SAN JOSE":[3.80972,-74.373222,"S"],"NUEVA GRANADA":[3.890317,-74.358357,"S"],"CONCEPCION":[3.919775,-74.341899,"S"],
  "TUNAL ALTO":[3.925264,-74.307252,"S"],"LAGUNITAS":[3.965664,-74.29784,"S"],"TUNAL BAJO":[3.973746,-74.351535,"S"],
  "LA UNION":[3.985594,-74.363598,"S"],"CHORRERAS":[3.99021,-74.283142,"S"],"SANTO DOMINGO":[4.007551,-74.345253,"S"],
  "LAS VEGAS":[4.015872,-74.26082,"S"],"SAN JUAN":[4.026197,-74.315937,"S"],"CAPITOLIO":[4.035512,-74.344735,"S"],
  "EL TOLDO":[4.061871,-74.296845,"S"],"LAS SOPAS":[4.08355,-74.208883,"B"],"LOS RIOS":[4.090123,-74.148196,"B"],
  "SAN ANTONIO":[4.095611,-74.304144,"S"],"LAS PALMAS":[4.144745,-74.161038,"B"],"LAS ANIMAS":[4.147987,-74.18392,"B"],
  "LAS AURAS":[4.17221,-74.172912,"B"],"NAZARETH":[4.172532,-74.147001,"B"],"TAQUECITOS":[4.178045,-74.219241,"B"],
  "PEÑALIZA":[4.184562,-74.130502,"B"],"LAGUNA VERDE":[4.186069,-74.161012,"B"],"RAIZAL":[4.187735,-74.142477,"B"],
  "SANTA ROSA":[4.200874,-74.189283,"B"],"BETANIA":[4.218452,-74.146157,"B"],"EL ITSMO":[4.231598,-74.176816,"B"],
  "EL TABACO":[4.264411,-74.152343,"B"]
};

const CAPITULOS = [
  {
    id: "leche",
    num: "I",
    folio: "Pág. 04 · La leche",
    kicker: "Crónica I · La leche",
    titulo: "Cinco familias, cinco formas de cuidar la leche",
    layout: "bleed",
    imgs: ["queso", "arequipe"],
    pie: "Queso campesino y arequipe. Imagen de referencia.",
    prods: ["queso", "mantequilla", "yogur", "arequipe", "sabajon"],
    productores: ["Clara Bersalid González", "Janeth Motavita", "Cristian Morales", "Auder Molina", "Rodrigo Díaz"]
  },
  {
    id: "abejas",
    num: "II",
    folio: "Pág. 05 · Las abejas",
    kicker: "Crónica II · Las abejas",
    titulo: "48 colmenas y cuatro santuarios",
    layout: "float-right",
    imgs: ["miel"],
    pie: "Miel de páramo, polen y chirunza. Imagen de referencia.",
    prods: ["miel", "polen", "chirunza"],
    productores: ["Diyer Prieto", "Nohely Santana", "Viviana Runza"]
  },
  {
    id: "tierra",
    num: "III",
    folio: "Pág. 06 · La tierra",
    kicker: "Crónica III · La tierra",
    titulo: "Empezó con una libra de semilla",
    layout: "diptych",
    imgs: ["papa", "arveja"],
    pie: "Papa nativa de Peñaliza y arveja fresca. Imagen de referencia.",
    prods: ["papa", "arveja"],
    productores: ["Isaac David Micán", "William Palacios"]
  },
  {
    id: "gallinero",
    num: "IV",
    folio: "Pág. 07 · El gallinero",
    kicker: "Crónica IV · El gallinero",
    titulo: "Gallinas criollas a pastoreo",
    layout: "float-right",
    imgs: ["huevos"],
    pie: "Huevos campesinos de San Juan. Imagen de referencia.",
    prods: ["huevos"],
    productores: ["Germán Rodríguez"]
  },
  {
    id: "manos",
    num: "V",
    folio: "Pág. 08 · Las manos",
    kicker: "Crónica V · Las manos",
    titulo: "Veinte años haciendo jabón en El Istmo",
    layout: "bleed",
    imgs: ["jabon"],
    pie: "Jabón antibacterial de Manantial del Aseo. Imagen de referencia.",
    prods: ["jabon"],
    productores: ["Rubén Darío Vásquez"]
  }
];

const PRODUCTOS = [
  { id:"queso", nombre:"Queso campesino", cant:"500 g", capitulo:"leche", img:"assets/navidad/v2/queso.webp", alt:"Queso campesino artesanal de Sumapaz", estado:"confirmado" },
  { id:"mantequilla", nombre:"Mantequilla", cant:"125 ml", capitulo:"leche", img:"assets/navidad/v2/mantequilla.webp", alt:"Mantequilla artesanal de suero y nata", estado:"confirmado" },
  { id:"yogur", nombre:"Yogur artesanal", cant:"500 ml", capitulo:"leche", img:"assets/navidad/v2/yogur.webp", alt:"Botella de yogur artesanal de Sumapaz", estado:"confirmado" },
  { id:"arequipe", nombre:"Arequipe", cant:"200 g", capitulo:"leche", img:"assets/navidad/v2/arequipe.webp", alt:"Frasco de arequipe artesanal", estado:"confirmado" },
  { id:"sabajon", nombre:"Sabajón", cant:"110 ml", capitulo:"leche", img:"assets/navidad/v2/sabajon.webp", alt:"Botella de sabajón tradicional de Sumapaz", estado:"confirmado" },
  { id:"miel", nombre:"Miel de páramo", cant:"120 ml", capitulo:"abejas", img:"assets/navidad/v2/miel.webp", alt:"Frasco de miel de páramo extraída a mano", estado:"confirmado" },
  { id:"polen", nombre:"Polen", cant:"120 ml", capitulo:"abejas", img:"assets/navidad/v2/polen.webp", alt:"Frasco de polen fresco de Sumapaz", estado:"confirmado" },
  { id:"chirunza", nombre:"Chirunza", cant:"100 ml", capitulo:"abejas", img:"assets/navidad/v2/chirunza.webp", alt:"Frasco de chirunza artesanal de Sumapaz", estado:"confirmado" },
  { id:"papa", nombre:"Papa nativa", cant:"500 g", capitulo:"tierra", img:"assets/navidad/v2/papa.webp", alt:"Papas nativas sembradas en Peñaliza", estado:"confirmado" },
  { id:"arveja", nombre:"Arveja", cant:"250 g", capitulo:"tierra", img:"assets/navidad/v2/arveja.webp", alt:"Arveja fresca cultivada en Sumapaz", estado:"confirmado" },
  { id:"huevos", nombre:"Huevos campesinos", cant:"15 und", capitulo:"gallinero", img:"assets/navidad/v2/huevos.webp", alt:"Huevos campesinos de gallinas a pastoreo", estado:"confirmado" },
  { id:"jabon", nombre:"Jabón antibacterial", cant:"500 ml", capitulo:"manos", img:"assets/navidad/v2/jabon.webp", alt:"Jabón antibacterial artesanal de El Istmo", estado:"confirmado" }
];

const PRODUCTORES = [
  {
    nombre:"Clara Bersalid González", lab:"L", emp:"Pasumalac", vereda:"BETANIA", tel:"3217565938", prods:["queso","mantequilla","yogur"],
    estado:"confirmado", historia_pendiente:false,
    historia:"En el centro poblado de Betania vive la señora Clara Bersalid González. Con su familia creó Pasumalac: su esposo recoge la leche de productores de varias veredas y ella la transforma en queso campesino, cuajada y mantequilla artesanal de suero y nata. Su emprendimiento también le da trabajo a las familias que le venden la leche.",
    cita:"Su esposo recoge la leche de productores de varias veredas y ella la transforma en queso campesino, cuajada y mantequilla artesanal de suero y nata."
  },
  {
    nombre:"Janeth Motavita", lab:"R", emp:"Lácteos Los Pinos", vereda:"TUNAL ALTO", tel:"3118333584", prods:["mantequilla","sabajon"],
    estado:"confirmado", historia_pendiente:false,
    historia:"En la vereda Tunal Alto, la señora Janeth Motavita lleva cerca de catorce años con Lácteos Los Pinos. Su familia ordeña y ella transforma la leche en quesos, yogures, mantequilla y sabajón, con recetas tradicionales y mucha creatividad.",
    cita:"Su familia ordeña y ella transforma la leche en quesos, yogures, mantequilla y sabajón, con recetas tradicionales y mucha creatividad."
  },
  {
    nombre:"Cristian Morales", lab:"RD", emp:"Almacén Camp", vereda:"NAZARETH", tel:"3118243974", prods:["yogur"],
    estado:"confirmado", historia_pendiente:false,
    historia:"En Nazareth, Cristian Morales sacó adelante Almacén Camp. Comenzó comprando queso campesino a los vecinos para venderlo en Bogotá; en 2021 retomó el negocio con muy poco capital y hoy atiende a las familias de Nazareth y Betania, con su propia línea de quesos y yogur, apoyado por sus hermanas.",
    cita:"En 2021 retomó el negocio con muy poco capital y hoy atiende a las familias de Nazareth y Betania, con su propia línea de quesos y yogur."
  },
  {
    nombre:"Auder Molina", lab:"L", emp:"Procamsu", vereda:"LAS ANIMAS", tel:"3114868733", prods:["queso","arequipe"],
    estado:"confirmado", historia_pendiente:false,
    historia:"Procamsu nació hacia 2002 con familias de la vereda Las Ánimas, que empezaron haciendo mermeladas con frutas silvestres. Con los años sumaron yogur, quesos y arequipe. Hoy reúne a cerca de 20 familias campesinas que siguen apostándole al trabajo en asociación.",
    cita:"Hoy reúne a cerca de 20 familias campesinas que siguen apostándole al trabajo en asociación."
  },
  {
    nombre:"Rodrigo Díaz", lab:null, emp:"Corposumavida", vereda:null, tel:"3208415020", prods:["queso","mantequilla"],
    estado:"pendiente", historia_pendiente:true,
    historia:"Rodrigo Díaz elabora queso y mantequilla campesina en Corposumavida.",
    cita:null
  },
  {
    nombre:"Diyer Prieto", lab:"LU", emp:"Apisuma · Santuario Apícola Villa María", vereda:"CAPITOLIO", tel:"3125183705", prods:["miel","polen","chirunza"],
    estado:"confirmado", historia_pendiente:false,
    historia:"En la finca Villa María, vereda Capitolio, Diyer Prieto y su familia cuidan 48 colmenas repartidas en cuatro santuarios. Hace unos tres años empezaron con una o dos colmenas; hoy rescatan enjambres que la comunidad iba a quemar o fumigar y enseñan a niños y adultos por qué las abejas son vitales para el páramo.",
    cita:"Hoy rescatan enjambres que la comunidad iba a quemar o fumigar y enseñan a niños y adultos por qué las abejas son vitales para el páramo."
  },
  {
    nombre:"Nohely Santana", lab:"R", emp:"Apisuma · Manantial de Amor", vereda:"LA UNION", tel:"3223475074", prods:["miel","polen","chirunza"],
    estado:"confirmado", historia_pendiente:false,
    historia:"Desde 2009, cuando recibió sus primeras colmenas, Nohely Santana cuida abejas en la vereda La Unión. Con más de quince años de experiencia y junto a su familia, produce miel de páramo extraída a mano y polen fresco, y rescata enjambres para que nadie los elimine.",
    cita:"Con más de quince años de experiencia y junto a su familia, produce miel de páramo extraída a mano y polen fresco."
  },
  {
    nombre:"Viviana Runza", lab:null, emp:"Apisuma", vereda:null, tel:"3217632269", prods:["miel","polen","chirunza"],
    estado:"pendiente", historia_pendiente:true,
    historia:"Viviana Runza hace parte de Apisuma y aporta miel, polen y chirunza a esta ancheta.",
    cita:null
  },
  {
    nombre:"Isaac David Micán", lab:"RU", emp:"Papa nativa de Peñaliza", vereda:"PEÑALIZA", tel:"3053968278", prods:["papa"],
    estado:"confirmado", historia_pendiente:false,
    historia:"En la vereda Peñaliza, don Isaac David Micán siembra papa nativa. Empezó con apenas una libra de semilla y hoy siembra cada quince días; los compradores de la ciudad le piden más de la que alcanza a cosechar. Abona con compost que él mismo prepara y devuelve al suelo las hojas y los tallos del cultivo.",
    cita:"Empezó con apenas una libra de semilla y hoy siembra cada quince días; abona con compost que él mismo prepara."
  },
  {
    nombre:"William Palacios", lab:null, emp:"Emprendimiento familiar", vereda:null, tel:"3118772136", prods:["arveja"],
    estado:"pendiente", historia_pendiente:true,
    historia:"William Palacios cultiva la arveja de tu ancheta.",
    cita:null
  },
  {
    nombre:"Germán Rodríguez", lab:"RD", emp:"Gallinas de la Montaña", vereda:"SAN JUAN", tel:"3001509483", prods:["huevos"],
    estado:"confirmado", historia_pendiente:false,
    historia:"En la vereda San Juan, don Germán Rodríguez y su esposa crían gallinas criollas campesinas a pastoreo. Hace unos cinco años crearon Gallinas de la Montaña, con una idea clara: huevos de páramo, con cuidado y alimentación natural.",
    cita:"Hace unos cinco años crearon Gallinas de la Montaña, con una idea clara: huevos de páramo, con cuidado y alimentación natural."
  },
  {
    nombre:"Rubén Darío Vásquez", lab:"LU", emp:"Manantial del Aseo", vereda:"EL ITSMO", tel:"3112791377", prods:["jabon"],
    estado:"confirmado", historia_pendiente:false,
    historia:"En la vereda El Istmo, don Rubén Darío Vásquez elabora a mano los productos de Manantial del Aseo. Empezó hace cerca de 20 años, después de una capacitación, y desde entonces prepara en su bodega rural jabones, desengrasantes y otros productos de aseo para las familias de la localidad. Su jabón antibacterial llega hoy a tu mesa.",
    cita:"Empezó hace cerca de 20 años, después de una capacitación, y desde entonces prepara en su bodega rural jabones para las familias de la localidad."
  }
];

// VALIDAR CON TEXTO OFICIAL
const SELLO_TEXTO = {
  estado: "pendiente",
  titulo: "Sello Hecho en Sumapaz · Alcaldía Local de Sumapaz",
  descripcion: "Identifica los productos elaborados por familias y asociaciones campesinas de la Localidad 20 de Bogotá.",
  respaldo: [
    "Origen territorial en la Localidad 20 de Sumapaz.",
    "Identificación de la familia o asociación productora en la ancheta."
  ],
  familias: [
    "Oficios aprendidos en casa y en veredas del páramo.",
    "Producción artesanal a pequeña escala en las dos cuencas."
  ]
};
